<?php
require_once '../config/database.php';
require_once '../includes/functions.php';
require_role(['admin']);

// CSRF protection for update and delete actions.
if (empty($_SESSION['campusfix_csrf'])) {
    $_SESSION['campusfix_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['campusfix_csrf'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string)($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $postedToken)) {
        http_response_code(403);
        exit('Invalid request token. Please refresh the page and try again.');
    }

    $id = filter_input(INPUT_POST, 'id', FILTER_VALIDATE_INT);
    if (!$id || $id < 1) {
        flash('Invalid complaint selected.');
        go('complaints.php');
    }

    $action = (string)($_POST['action'] ?? '');

    // A complaint can only be deleted from its detail/review page.
    if ($action === 'delete') {
        $find = $pdo->prepare('SELECT photo FROM complaints WHERE id = ?');
        $find->execute([$id]);
        $complaint = $find->fetch();

        if (!$complaint) {
            flash('This complaint was not found. It may already have been deleted.');
            go('complaints.php');
        }

        try {
            $pdo->beginTransaction();
            $delete = $pdo->prepare('DELETE FROM complaints WHERE id = ?');
            $delete->execute([$id]);

            if ($delete->rowCount() !== 1) {
                throw new RuntimeException('The complaint could not be deleted.');
            }

            // complaint_updates are removed by ON DELETE CASCADE;
            // notifications keep their records and have complaint_id set to NULL.
            $pdo->commit();

            // Remove the related uploaded image, if one exists.
            if (!empty($complaint['photo'])) {
                $photoName = basename((string)$complaint['photo']);
                $uploadDir = realpath(__DIR__ . '/../uploads/complaints');
                if ($uploadDir !== false && $photoName !== '' && $photoName !== '.') {
                    $photoPath = $uploadDir . DIRECTORY_SEPARATOR . $photoName;
                    if (is_file($photoPath)) {
                        @unlink($photoPath);
                    }
                }
            }

            flash('Complaint #' . $id . ' was deleted successfully.');
            go('complaints.php');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('CampusFix complaint deletion failed: ' . $e->getMessage());
            flash('Unable to delete this complaint. Please check the database settings and try again.');
            go('complaints.php?id=' . $id);
        }
    }

    // Update complaint status, priority and assigned maintenance staff.
    if ($action === 'update') {
        $staffId = (int)($_POST['assigned_to'] ?? 0);
        $priority = (string)($_POST['priority'] ?? 'Medium');
        $status = (string)($_POST['status'] ?? 'Pending');

        if (!in_array($priority, ['Low', 'Medium', 'High', 'Urgent'], true) ||
            !in_array($status, ['Pending', 'Assigned', 'In Progress', 'Resolved', 'Rejected'], true)) {
            flash('Invalid priority or status selected.');
            go('complaints.php?id=' . $id);
        }

        if ($staffId > 0) {
            $staffCheck = $pdo->prepare("SELECT id FROM users WHERE id = ? AND role = 'maintenance' AND is_active = 1");
            $staffCheck->execute([$staffId]);
            if (!$staffCheck->fetchColumn()) {
                flash('Please select a valid active maintenance staff member.');
                go('complaints.php?id=' . $id);
            }
        }

        $ownerCheck = $pdo->prepare('SELECT user_id FROM complaints WHERE id = ?');
        $ownerCheck->execute([$id]);
        $ownerId = $ownerCheck->fetchColumn();

        if (!$ownerId) {
            flash('This complaint was not found.');
            go('complaints.php');
        }

        try {
            $pdo->beginTransaction();
            $update = $pdo->prepare('UPDATE complaints SET assigned_to = ?, priority = ?, status = ? WHERE id = ?');
            $update->execute([$staffId ?: null, $priority, $status, $id]);

            $message = trim((string)($_POST['message'] ?? ''));
            if ($message === '') {
                $message = 'Administrator updated the complaint.';
            }

            $history = $pdo->prepare('INSERT INTO complaint_updates (complaint_id, user_id, status, message) VALUES (?, ?, ?, ?)');
            $history->execute([$id, (int)current_user()['id'], $status, $message]);
            notify_user($pdo, (int)$ownerId, 'Your complaint #' . $id . ' status is now ' . $status . '.', $id);

            if ($staffId > 0) {
                notify_user($pdo, $staffId, 'A complaint #' . $id . ' has been assigned to you.', $id);
            }

            $pdo->commit();
            flash('Complaint updated successfully.');
            go('complaints.php?id=' . $id);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('CampusFix complaint update failed: ' . $e->getMessage());
            flash('Unable to update this complaint. Please try again.');
            go('complaints.php?id=' . $id);
        }
    }

    flash('Invalid action.');
    go('complaints.php?id=' . $id);
}

// Search and list complaints. The list contains a View Details button only;
// the Delete button is shown after the administrator opens a complaint.
$q = trim((string)($_GET['q'] ?? ''));
$sql = 'SELECT c.id, c.title, c.priority, c.status, c.created_at,
               reporter.name AS reporter_name,
               cat.name AS category_name,
               loc.name AS location_name,
               staff.name AS staff_name
        FROM complaints c
        JOIN users reporter ON reporter.id = c.user_id
        JOIN categories cat ON cat.id = c.category_id
        JOIN locations loc ON loc.id = c.location_id
        LEFT JOIN users staff ON staff.id = c.assigned_to';
$params = [];

if ($q !== '') {
    $sql .= ' WHERE c.title LIKE ? OR reporter.name LIKE ? OR c.status LIKE ? OR cat.name LIKE ? OR loc.name LIKE ?';
    $like = '%' . $q . '%';
    $params = [$like, $like, $like, $like, $like];
}

$sql .= ' ORDER BY c.created_at DESC';
$listStmt = $pdo->prepare($sql);
$listStmt->execute($params);
$rows = $listStmt->fetchAll();

// Load full complaint information only when View Details is selected.
$selected = null;
$updates = [];
if (isset($_GET['id'])) {
    $selectedId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
    if ($selectedId && $selectedId > 0) {
        $detailStmt = $pdo->prepare(
            'SELECT c.*, reporter.name AS reporter_name, reporter.email AS reporter_email,
                    cat.name AS category_name, loc.name AS location_name,
                    staff.name AS staff_name
             FROM complaints c
             JOIN users reporter ON reporter.id = c.user_id
             JOIN categories cat ON cat.id = c.category_id
             JOIN locations loc ON loc.id = c.location_id
             LEFT JOIN users staff ON staff.id = c.assigned_to
             WHERE c.id = ?'
        );
        $detailStmt->execute([$selectedId]);
        $selected = $detailStmt->fetch();

        if ($selected) {
            $historyStmt = $pdo->prepare(
                'SELECT cu.status, cu.message, cu.created_at, u.name AS actor_name
                 FROM complaint_updates cu
                 JOIN users u ON u.id = cu.user_id
                 WHERE cu.complaint_id = ?
                 ORDER BY cu.created_at DESC'
            );
            $historyStmt->execute([$selectedId]);
            $updates = $historyStmt->fetchAll();
        } else {
            flash('The selected complaint could not be found.');
        }
    }
}

$staff = $pdo->query("SELECT id, name FROM users WHERE role = 'maintenance' AND is_active = 1 ORDER BY name")->fetchAll();
$page_title = $selected ? 'Review complaint' : 'Manage complaints';
require '../includes/header.php';
?>

<h2 class="page-title">Complaint management</h2>
<p class="text-muted">Open a complaint to review its full details. You can delete it from the review page after checking the information.</p>

<?php if ($selected): ?>
    <div class="card p-4 my-3">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div>
                <small class="text-muted">Complaint #<?= (int)$selected['id'] ?></small>
                <h4 class="mb-0"><?= e($selected['title']) ?></h4>
            </div>
            <?= status_badge($selected['status']) ?>
        </div>

        <h5 class="mt-2">Complaint details</h5>
        <div class="row g-3 mb-3">
            <div class="col-md-6"><strong>Reported by:</strong><br><?= e($selected['reporter_name']) ?></div>
            <div class="col-md-6"><strong>Reporter email:</strong><br><?= e($selected['reporter_email']) ?></div>
            <div class="col-md-4"><strong>Category:</strong><br><?= e($selected['category_name']) ?></div>
            <div class="col-md-4"><strong>Location:</strong><br><?= e($selected['location_name']) ?></div>
            <div class="col-md-4"><strong>Room number:</strong><br><?= e($selected['room_number'] ?: 'Not provided') ?></div>
            <div class="col-md-4"><strong>Priority:</strong><br><?= e($selected['priority']) ?></div>
            <div class="col-md-4"><strong>Assigned staff:</strong><br><?= e($selected['staff_name'] ?: 'Not assigned') ?></div>
            <div class="col-md-4"><strong>Submitted:</strong><br><?= e($selected['created_at']) ?></div>
            <div class="col-md-4"><strong>Last updated:</strong><br><?= e($selected['updated_at']) ?></div>
        </div>

        <div class="mb-3">
            <strong>Description</strong>
            <div class="border rounded p-3 mt-1 bg-light"><?= nl2br(e($selected['description'])) ?></div>
        </div>

        <?php if (!empty($selected['photo'])): ?>
            <?php $photoName = basename((string)$selected['photo']); ?>
            <div class="mb-3">
                <strong>Attached photo</strong><br>
                <a href="../uploads/complaints/<?= rawurlencode($photoName) ?>" target="_blank" rel="noopener">
                    <img src="../uploads/complaints/<?= rawurlencode($photoName) ?>" alt="Complaint attachment" class="img-fluid rounded border mt-2" style="max-width: 520px; max-height: 420px; object-fit: contain;">
                </a>
            </div>
        <?php else: ?>
            <p class="text-muted"><em>No photo was attached to this complaint.</em></p>
        <?php endif; ?>

        <hr>
        <h5>Progress history</h5>
        <?php if ($updates): ?>
            <?php foreach ($updates as $update): ?>
                <div class="border-start border-3 ps-3 py-2 mb-2">
                    <div class="d-flex flex-wrap justify-content-between gap-2">
                        <strong><?= e($update['actor_name']) ?></strong>
                        <small class="text-muted"><?= e($update['created_at']) ?></small>
                    </div>
                    <div><?= nl2br(e($update['message'])) ?></div>
                    <?php if (!empty($update['status'])): ?><?= status_badge($update['status']) ?><?php endif; ?>
                </div>
            <?php endforeach; ?>
        <?php else: ?>
            <p class="text-muted">No progress updates have been recorded yet.</p>
        <?php endif; ?>

        <hr class="my-4">
        <h5>Update complaint</h5>
        <form method="post" action="complaints.php?id=<?= (int)$selected['id'] ?>" class="mb-4">
            <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="id" value="<?= (int)$selected['id'] ?>">
            <div class="row g-3">
                <div class="col-md-4">
                    <label class="form-label">Assign maintenance staff</label>
                    <select class="form-select" name="assigned_to">
                        <option value="0">Unassigned</option>
                        <?php foreach ($staff as $member): ?>
                            <option value="<?= (int)$member['id'] ?>" <?= (int)$selected['assigned_to'] === (int)$member['id'] ? 'selected' : '' ?>><?= e($member['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Priority</label>
                    <select class="form-select" name="priority">
                        <?php foreach (['Low', 'Medium', 'High', 'Urgent'] as $value): ?>
                            <option value="<?= e($value) ?>" <?= $selected['priority'] === $value ? 'selected' : '' ?>><?= e($value) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label">Status</label>
                    <select class="form-select" name="status">
                        <?php foreach (['Pending', 'Assigned', 'In Progress', 'Resolved', 'Rejected'] as $value): ?>
                            <option value="<?= e($value) ?>" <?= $selected['status'] === $value ? 'selected' : '' ?>><?= e($value) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="col-md-12">
                    <label class="form-label">Progress message</label>
                    <input class="form-control" name="message" placeholder="Add a progress note (optional)">
                </div>
            </div>
            <button class="btn btn-primary mt-3" type="submit"><i class="bi bi-save me-1"></i>Save update</button>
            <a class="btn btn-outline-secondary mt-3" href="complaints.php">Back to complaint list</a>
        </form>

        <div class="border border-danger rounded p-3">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-3">
                <div>
                    <h6 class="text-danger mb-1">Delete after reviewing</h6>
                    <small class="text-muted">This permanently deletes the complaint, its progress history and its uploaded photo.</small>
                </div>
                <form method="post" action="complaints.php" onsubmit="return confirm('You have reviewed complaint #<?= (int)$selected['id'] ?>. Permanently delete it? This action cannot be undone.');">
                    <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                    <input type="hidden" name="action" value="delete">
                    <input type="hidden" name="id" value="<?= (int)$selected['id'] ?>">
                    <button class="btn btn-danger" type="submit"><i class="bi bi-trash me-1"></i>Delete this complaint</button>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<form class="my-3" method="get" action="complaints.php">
    <div class="input-group">
        <input class="form-control" name="q" placeholder="Search title, reporter, category, location or status" value="<?= e($q) ?>">
        <button class="btn btn-outline-primary" type="submit">Search</button>
        <?php if ($q !== ''): ?><a class="btn btn-outline-secondary" href="complaints.php">Clear</a><?php endif; ?>
    </div>
</form>

<div class="card p-3">
    <div class="table-responsive">
        <table class="table align-middle">
            <thead>
                <tr>
                    <th>ID</th><th>Issue</th><th>Reporter</th><th>Category</th><th>Location</th>
                    <th>Priority</th><th>Status</th><th>Staff</th><th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row): ?>
                    <tr>
                        <td>#<?= (int)$row['id'] ?></td>
                        <td><?= e($row['title']) ?></td>
                        <td><?= e($row['reporter_name']) ?></td>
                        <td><?= e($row['category_name']) ?></td>
                        <td><?= e($row['location_name']) ?></td>
                        <td><?= e($row['priority']) ?></td>
                        <td><?= status_badge($row['status']) ?></td>
                        <td><?= e($row['staff_name'] ?: '—') ?></td>
                        <td class="text-nowrap">
                            <a class="btn btn-sm btn-outline-primary" href="complaints.php?id=<?= (int)$row['id'] ?>">
                                <i class="bi bi-eye me-1"></i>View Details
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if (!$rows): ?><p class="text-muted mb-0">No complaints found.</p><?php endif; ?>
</div>

<?php require '../includes/footer.php'; ?>

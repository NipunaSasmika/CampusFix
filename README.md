# CampusFix – Smart Campus Maintenance Reporting and Tracking System

A PHP + MySQL university maintenance reporting application.

## Requirements
- XAMPP (PHP 8.0+ and MySQL/MariaDB)
- Modern browser
- Internet connection for Bootstrap CDN assets (or download Bootstrap locally)

## Installation
1. Copy the `campusfix` folder into `C:\xampp\htdocs\`.
2. Start Apache and MySQL from XAMPP Control Panel.
3. Open `http://localhost/phpmyadmin`.
4. Import `database/campusfix_db.sql`.
5. If your MySQL credentials differ, update `config/database.php`.
6. Open `http://localhost/campusfix/`.

## Demo accounts
The SQL file seeds these accounts. Password for all: `Password123!`
- Admin: `admin@campusfix.local`
- Maintenance: `maintenance@campusfix.local`
- Student: `student@campusfix.local`


## Implemented modules
- Registration for students and lecturers; session login and role checks
- Student/lecturer complaint submission, image upload, search/filter and tracking history
- Admin complaint assignment, priority/status management, user activation, categories, locations and CSV reports
- Maintenance assigned task list and status/progress updates
- In-app notifications

## Notes
- This is a working academic MVP starter, not a production-hardened university deployment. Configure HTTPS, email delivery, CSRF tokens, audit logging, backup policies and stricter upload content inspection before production use.
- Image uploads are restricted by extension and size; deploy with server-side MIME validation and randomized storage outside the public web root for production.
- Bootstrap and Bootstrap Icons load from public CDNs.

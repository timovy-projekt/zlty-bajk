-- Prvá inštalácia databázy.
-- Spúšťať cez klienta mysql z koreňového priečinka projektu.

SOURCE database/changes/001_create_database.sql;
SOURCE database/changes/002_create_tables.sql;
SOURCE database/changes/003_align_users_with_laravel.sql;
SOURCE database/changes/004_extend_user_registration.sql;
SOURCE database/changes/005_extend_rental_applications.sql;
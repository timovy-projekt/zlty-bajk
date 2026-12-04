-- ============================================================
-- 005_extend_rental_applications.sql
-- MySQL 8.4 / City Bikes
--
-- Predpoklad: skripty 001–004 už boli vykonané.
-- Jednorazový skript. Pri chybe zastav vykonávanie.
--
-- Dopĺňa typy bicyklov, termín žiadosti a obmedzenie
-- na jednu nevybavenú žiadosť na používateľa.
-- ============================================================

USE city_bikes;

SET NAMES utf8mb4;


-- 1. Číselník typov.
-- Kódy zodpovedajú existujúcemu formuláru a validácii BE.

CREATE TABLE bike_types (
    id SMALLINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code VARCHAR(30) NOT NULL,
    name VARCHAR(100) NOT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_bike_types_code (code)
)
ENGINE = InnoDB
DEFAULT CHARSET = utf8mb4
COLLATE = utf8mb4_unicode_ci;

INSERT INTO bike_types (id, code, name)
VALUES
    (1, 'standard', 'Standard'),
    (2, 'junior',   'Junior'),
    (3, 'senior',   'Senior');


-- 2. Typ konkrétneho bicykla.
-- Obsahuje kód z číselníka, napríklad 'junior'.
-- Model zostáva samostatným údajom.
-- Existujúce bicykle zostanú nezaradené, teda NULL.

ALTER TABLE bikes
    ADD COLUMN bike_type VARCHAR(30) NULL
        AFTER model,

    ADD CONSTRAINT fk_bikes_type
        FOREIGN KEY (bike_type)
        REFERENCES bike_types (code);


-- 3. Požadovaný termín a typ pri žiadosti.
-- start_date a bike_type zodpovedajú názvom vo formulári.
-- end_date vypočíta a uloží backend.
--
-- Staršie žiadosti môžu mať všetky tri údaje NULL.
-- Inak musia byť vyplnené všetky a koniec musí nasledovať
-- po začiatku.
--
-- pending_user_id vypočítava MySQL.
-- UNIQUE povolí iba jednu žiadosť submitted na používateľa.
-- Schválené, zamietnuté a zrušené žiadosti neobmedzuje.
--
-- Ak už má používateľ viac žiadostí submitted,
-- tento ALTER zlyhá. Existujúce údaje sa automaticky nemažú.

ALTER TABLE rental_applications
    ADD COLUMN start_date DATE NULL
        AFTER user_id,

    ADD COLUMN end_date DATE NULL
        AFTER start_date,

    ADD COLUMN bike_type VARCHAR(30) NULL
        AFTER end_date,

    ADD COLUMN pending_user_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (
            CASE
                WHEN status = 'submitted' THEN user_id
                ELSE NULL
            END
        ) VIRTUAL,

    ADD CONSTRAINT fk_applications_bike_type
        FOREIGN KEY (bike_type)
        REFERENCES bike_types (code),

    ADD CONSTRAINT chk_applications_requested_details
        CHECK (
            (
                start_date IS NULL
                AND end_date IS NULL
                AND bike_type IS NULL
            )
            OR
            (
                start_date IS NOT NULL
                AND end_date IS NOT NULL
                AND bike_type IS NOT NULL
                AND end_date > start_date
            )
        ),

    ADD UNIQUE KEY uq_applications_pending_user (
        pending_user_id
    );
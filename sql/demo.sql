-- =============================================================================
-- DEMO data for development and testing only. Never load on the production server.
-- Every account below uses the password:  Password123!
--
--   username     role            notes
--   admin        Administrator
--   secretary    Personnel       Barangay Secretary
--   captain      Official        Punong Barangay
--   maria        Resident        verified, has a household
--   juan         Resident        UNVERIFIED (cannot submit requests until verified)
-- =============================================================================

SET NAMES utf8mb4;

SET @pw = '$2y$10$r0fIvbDjaAtagrssJ5ir5.R5rnDl1mEMUIF3cTzc8gjJdAdwyFvH.';

INSERT INTO user_account (username, password_hash, role, display_name) VALUES
('admin',     @pw, 'Administrator', 'Carlo D. Navarro'),
('secretary', @pw, 'Personnel',     'Elena R. Bautista'),
('captain',   @pw, 'Official',      'Roberto C. Mendoza');

INSERT INTO household (household_number, purok, street_address) VALUES
('HH-0001', 'Purok 3 - Mabuhay', '142 Acacia St.');

INSERT INTO resident
    (household_id, first_name, middle_name, last_name, sex, birth_date, civil_status, contact_number, email,
     purok, street_address, id_type, id_number, verification_status)
VALUES
(LAST_INSERT_ID(), 'Maria', 'Santos', 'Dela Cruz', 'Female', '1996-05-14', 'Single', '09175550192',
 'maria.delacruz@example.com', 'Purok 3 - Mabuhay', '142 Acacia St.', 'PhilSys National ID', '1234-5678-9012-3456', 'Verified');

SET @maria = LAST_INSERT_ID();
UPDATE household SET head_resident_id = @maria WHERE household_number = 'HH-0001';

INSERT INTO resident
    (first_name, middle_name, last_name, sex, birth_date, civil_status, contact_number,
     purok, street_address, id_type, id_number, verification_status)
VALUES
('Juan', 'Perez', 'Reyes', 'Male', '1985-02-03', 'Married', '09185550111',
 'Purok 1 - Maligaya', '7 Narra St.', 'Voter''s ID', 'VIN-0001-2345', 'Unverified');

SET @juan = LAST_INSERT_ID();

INSERT INTO user_account (resident_id, username, password_hash, role, display_name) VALUES
(@maria, 'maria', @pw, 'Resident', 'Maria S. Dela Cruz'),
(@juan,  'juan',  @pw, 'Resident', 'Juan P. Reyes');

INSERT INTO announcement (title, summary, content, category, is_pinned, posted_by) VALUES
('Barangay Lumbo General Assembly — December 14, 2026',
 'All residents are invited to the Q4 Barangay Assembly at the Lumbo Covered Court, 9:00 AM.',
 'Topics include the 2027 Barangay Budget, the flood-drainage clean-up schedule per purok, and the new Resident Portal for document requests.',
 'Assembly', 1, (SELECT account_id FROM user_account WHERE username = 'secretary')),
('Holiday Office Hours and Document Pickup',
 'The releasing window is open Monday to Friday, 8:00 AM to 5:00 PM.',
 'Requests marked Ready for Pickup may be claimed by presenting the reference number and a valid ID.',
 'Advisory', 0, (SELECT account_id FROM user_account WHERE username = 'secretary'));

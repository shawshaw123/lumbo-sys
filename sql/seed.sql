-- =============================================================================
-- Seed data: the five document types and DEMO accounts for development.
-- Every demo account uses the password  Password123!
-- Do NOT load the demo accounts on the barangay's production server; tools/install.php
-- loads this file only when run with --demo.
-- =============================================================================

SET NAMES utf8mb4;

-- -----------------------------------------------------------------------------
-- Document types (manuscript scope: the five documents)
-- requirements: what the resident must attach. key = request_attachment.requirement
-- -----------------------------------------------------------------------------
INSERT INTO document_type
    (document_name, description, fee, processing_days, template_file, is_offered, control_prefix, requirements, requires_photo)
VALUES
('Barangay Clearance',
 'General clearance for employment, NBI or police clearance, and local transactions.',
 50.00, 1, 'barangay_clearance.html', 1, 'BC',
 '[{"key":"valid_id","label":"Valid government or school ID","mimes":["image/jpeg","image/png","application/pdf"]}]', 0),

('Certificate of Residency',
 'Official proof of residence in Barangay Lumbo for banking, school, or ID applications.',
 50.00, 1, 'certificate_of_residency.html', 1, 'CR',
 '[{"key":"valid_id","label":"Valid ID showing a Barangay Lumbo address","mimes":["image/jpeg","image/png","application/pdf"]}]', 0),

('Certificate of Indigency',
 'Issued free of charge for medical, scholarship, or financial assistance.',
 0.00, 1, 'certificate_of_indigency.html', 1, 'CI',
 '[{"key":"valid_id","label":"Valid ID, or Voter''s, Senior Citizen, or PWD ID","mimes":["image/jpeg","image/png","application/pdf"]}]', 0),

('Barangay ID',
 'Official Barangay Lumbo identification card for local transactions.',
 100.00, 3, 'barangay_id.html', 1, 'BID',
 '[{"key":"valid_id","label":"Valid ID or proof of residency","mimes":["image/jpeg","image/png","application/pdf"]},{"key":"photo","label":"Recent 1x1 or 2x2 ID photo, white background","mimes":["image/jpeg","image/png"]}]', 1),

('Business Certification',
 'Barangay endorsement required for new or renewing business permits.',
 150.00, 2, 'business_certification.html', 1, 'BUS',
 '[{"key":"valid_id","label":"Valid ID of the business owner","mimes":["image/jpeg","image/png","application/pdf"]},{"key":"business_proof","label":"DTI registration or lease contract","mimes":["image/jpeg","image/png","application/pdf"]}]', 0);

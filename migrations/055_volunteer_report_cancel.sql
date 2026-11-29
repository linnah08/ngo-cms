-- Volunteers: a report sent by mistake can be cancelled (анулиран). It keeps
-- its number, stays visible, and counts neither towards the limit nor for payment.
ALTER TABLE volunteer_reports
  MODIFY status ENUM('submitted','reimbursed','cancelled') NOT NULL DEFAULT 'submitted';

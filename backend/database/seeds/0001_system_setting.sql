-- =============================================================================
-- Seed 0001 · system_setting
-- PRD §7 "SYSTEM SETTINGS SEED" — keys and values verbatim from the PRD.
-- (PRD left Description empty for PAYOUT_L3..L9; descriptive text added.)
--
-- Idempotent: re-running never overwrites an existing value
-- (ON DUPLICATE KEY UPDATE is a no-op). If a value has drifted from the PRD,
-- `php bin/db.php verify` reports it as FAIL instead of silently "fixing" it.
-- =============================================================================

INSERT INTO system_setting (SettingKey, SettingValue, Description) VALUES
    ('CONTRIBUTION_AMOUNT',  '5000.00',   'Fixed contribution per Board Contribution'),
    ('REINSERTION_FEE',      '5000.00',   'Deducted from L9 payout'),
    ('REFERRAL_BONUS_L2',    '1250.00',   'Paid only if HasReferred = 1'),
    ('PAYOUT_L3',            '7500.00',   'Gross payout on reaching L3 (Bronze-1)'),
    ('PAYOUT_L4',            '5000.00',   'Gross payout on reaching L4 (Silver-2)'),
    ('PAYOUT_L5',            '15000.00',  'Gross payout on reaching L5 (Silver-1)'),
    ('PAYOUT_L6',            '12500.00',  'Gross payout on reaching L6 (Gold-2)'),
    ('PAYOUT_L7',            '62500.00',  'Gross payout on reaching L7 (Gold-1)'),
    ('PAYOUT_L8',            '62500.00',  'Gross payout on reaching L8 (Platinum-2)'),
    ('PAYOUT_L9_GROSS',      '375000.00', 'Gross payout on reaching L9 (Platinum-1); net 370000.00 after REINSERTION_FEE'),
    ('RISK_FUND_TARGET_PCT', '10',        'Target % of annual contributions'),
    ('WEEKLY_PAYOUT_DAY',    'FRIDAY',    'Day batch runs')
ON DUPLICATE KEY UPDATE SettingKey = SettingKey;

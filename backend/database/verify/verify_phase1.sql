-- =============================================================================
-- Phase 1 verification — Digital Adashe database
-- Returns one row per check: CheckGroup, CheckName, Expected, Actual, Result.
-- Every Result must be PASS. Run via:
--     php bin/db.php verify            (exits 1 on any FAIL)
-- or  mysql -u <user> -p <db> < database/verify/verify_phase1.sql
-- Read-only: performs SELECTs only.
-- =============================================================================

-- Match the schema collation so literals and columns can be UNIONed
-- (mysql CLI defaults to utf8mb4_0900_ai_ci).
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

SELECT CheckGroup, CheckName, Expected, Actual,
       IF(Actual <=> Expected, 'PASS', 'FAIL') AS Result
FROM (

    -- ---------------------------------------------------------------- payouts
    -- Headline gate items: compared as exact 2-dp strings
              SELECT 'payout' AS CheckGroup, 'fn_GetPayoutAmount(''L9'')' AS CheckName, '375000.00' AS Expected, CAST(fn_GetPayoutAmount('L9') AS CHAR) AS Actual
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''L2'')', '1250.00',  CAST(fn_GetPayoutAmount('L2') AS CHAR)
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''L3'')', '7500.00',  CAST(fn_GetPayoutAmount('L3') AS CHAR)
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''L4'')', '5000.00',  CAST(fn_GetPayoutAmount('L4') AS CHAR)
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''L5'')', '15000.00', CAST(fn_GetPayoutAmount('L5') AS CHAR)
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''L6'')', '12500.00', CAST(fn_GetPayoutAmount('L6') AS CHAR)
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''L7'')', '62500.00', CAST(fn_GetPayoutAmount('L7') AS CHAR)
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''L8'')', '62500.00', CAST(fn_GetPayoutAmount('L8') AS CHAR)
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''L1'') (no payout)', '0.00', CAST(fn_GetPayoutAmount('L1') AS CHAR)
    UNION ALL SELECT 'payout', 'fn_GetPayoutAmount(''X'') (unknown)',    '0.00', CAST(fn_GetPayoutAmount('X')  AS CHAR)
    UNION ALL SELECT 'payout', 'L9 net = fn(L9) - REINSERTION_FEE', '370000.00',
        CAST(fn_GetPayoutAmount('L9') - CAST((SELECT SettingValue FROM system_setting WHERE SettingKey = 'REINSERTION_FEE') AS DECIMAL(15,2)) AS CHAR)

    -- ---------------------------------------------------- seed == function
    UNION ALL SELECT 'seed', 'CONTRIBUTION_AMOUNT', '5000.00',   (SELECT SettingValue FROM system_setting WHERE SettingKey = 'CONTRIBUTION_AMOUNT')
    UNION ALL SELECT 'seed', 'REINSERTION_FEE',     '5000.00',   (SELECT SettingValue FROM system_setting WHERE SettingKey = 'REINSERTION_FEE')
    UNION ALL SELECT 'seed', 'REFERRAL_BONUS_L2',   '1250.00',   (SELECT SettingValue FROM system_setting WHERE SettingKey = 'REFERRAL_BONUS_L2')
    UNION ALL SELECT 'seed', 'PAYOUT_L3',           '7500.00',   (SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L3')
    UNION ALL SELECT 'seed', 'PAYOUT_L4',           '5000.00',   (SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L4')
    UNION ALL SELECT 'seed', 'PAYOUT_L5',           '15000.00',  (SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L5')
    UNION ALL SELECT 'seed', 'PAYOUT_L6',           '12500.00',  (SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L6')
    UNION ALL SELECT 'seed', 'PAYOUT_L7',           '62500.00',  (SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L7')
    UNION ALL SELECT 'seed', 'PAYOUT_L8',           '62500.00',  (SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L8')
    UNION ALL SELECT 'seed', 'PAYOUT_L9_GROSS',     '375000.00', (SELECT SettingValue FROM system_setting WHERE SettingKey = 'PAYOUT_L9_GROSS')
    UNION ALL SELECT 'seed', 'RISK_FUND_TARGET_PCT','10',        (SELECT SettingValue FROM system_setting WHERE SettingKey = 'RISK_FUND_TARGET_PCT')
    UNION ALL SELECT 'seed', 'WEEKLY_PAYOUT_DAY',   'FRIDAY',    (SELECT SettingValue FROM system_setting WHERE SettingKey = 'WEEKLY_PAYOUT_DAY')
    UNION ALL SELECT 'seed', 'seed values == fn_GetPayoutAmount (L2..L9)', '8',
        CAST((SELECT COUNT(*) FROM system_setting s
               JOIN (SELECT 'REFERRAL_BONUS_L2' k, 'L2' l UNION ALL SELECT 'PAYOUT_L3','L3'
                     UNION ALL SELECT 'PAYOUT_L4','L4' UNION ALL SELECT 'PAYOUT_L5','L5'
                     UNION ALL SELECT 'PAYOUT_L6','L6' UNION ALL SELECT 'PAYOUT_L7','L7'
                     UNION ALL SELECT 'PAYOUT_L8','L8' UNION ALL SELECT 'PAYOUT_L9_GROSS','L9') m
                 ON m.k = s.SettingKey
              WHERE CAST(s.SettingValue AS DECIMAL(15,2)) = fn_GetPayoutAmount(m.l)) AS CHAR)

    -- ------------------------------------------------------- board names
    UNION ALL SELECT 'fn', 'fn_GetBoardName L1..L9',
        'Bronze-3,Bronze-2,Bronze-1,Silver-2,Silver-1,Gold-2,Gold-1,Platinum-2,Platinum-1',
        CONCAT_WS(',', fn_GetBoardName('L1'), fn_GetBoardName('L2'), fn_GetBoardName('L3'),
                       fn_GetBoardName('L4'), fn_GetBoardName('L5'), fn_GetBoardName('L6'),
                       fn_GetBoardName('L7'), fn_GetBoardName('L8'), fn_GetBoardName('L9'))
    UNION ALL SELECT 'fn', 'fn_GetMinPartnersForLevel L1..L9',
        '1,4,8,16,32,64,128,256,512',
        CONCAT_WS(',', fn_GetMinPartnersForLevel('L1'), fn_GetMinPartnersForLevel('L2'), fn_GetMinPartnersForLevel('L3'),
                       fn_GetMinPartnersForLevel('L4'), fn_GetMinPartnersForLevel('L5'), fn_GetMinPartnersForLevel('L6'),
                       fn_GetMinPartnersForLevel('L7'), fn_GetMinPartnersForLevel('L8'), fn_GetMinPartnersForLevel('L9'))

    -- ------------------------------------------------------------ tables
    UNION ALL SELECT 'schema', 'tables present (17 PRD tables)', '17',
        CAST((SELECT COUNT(*) FROM information_schema.TABLES
               WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE'
                 AND TABLE_NAME IN ('personal_identity','board_contribution','board_matrix','payout_ledger',
                                    'referral_event','reinsertion_log','wallet_transaction','contribution_payment',
                                    'admin_user','risk_fund_ledger','risk_claim','benefit_item','benefit_claim',
                                    'security_incident','audit_log','notification','system_setting')) AS CHAR)
    UNION ALL SELECT 'schema', 'all PRD tables InnoDB + utf8mb4_unicode_ci', '17',
        CAST((SELECT COUNT(*) FROM information_schema.TABLES
               WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB' AND TABLE_COLLATION = 'utf8mb4_unicode_ci'
                 AND TABLE_NAME IN ('personal_identity','board_contribution','board_matrix','payout_ledger',
                                    'referral_event','reinsertion_log','wallet_transaction','contribution_payment',
                                    'admin_user','risk_fund_ledger','risk_claim','benefit_item','benefit_claim',
                                    'security_incident','audit_log','notification','system_setting')) AS CHAR)
    UNION ALL SELECT 'schema', 'money columns are DECIMAL(15,2) (no FLOAT/DOUBLE)', '0',
        CAST((SELECT COUNT(*) FROM information_schema.COLUMNS
               WHERE TABLE_SCHEMA = DATABASE() AND DATA_TYPE IN ('float','double','real')) AS CHAR)

    -- ------------------------------------------------------------- views
    UNION ALL SELECT 'schema', 'views present (7 PRD views)', '7',
        CAST((SELECT COUNT(*) FROM information_schema.VIEWS
               WHERE TABLE_SCHEMA = DATABASE()
                 AND TABLE_NAME IN ('v_member_dashboard','v_board_contribution_status','v_network_summary',
                                    'v_payout_summary','v_referral_eligibility','v_risk_fund_balance',
                                    'v_admin_dashboard_kpis')) AS CHAR)

    -- -------------------------------------------------------- routines
    UNION ALL SELECT 'schema', 'functions present (5 PRD functions)', '5',
        CAST((SELECT COUNT(*) FROM information_schema.ROUTINES
               WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'FUNCTION'
                 AND ROUTINE_NAME IN ('fn_GetPayoutAmount','fn_GetMinPartnersForLevel','fn_GetBoardName',
                                      'fn_GenerateUuid','fn_CountDownlines')) AS CHAR)
    UNION ALL SELECT 'schema', 'procedures present (7 PRD procedures)', '7',
        CAST((SELECT COUNT(*) FROM information_schema.ROUTINES
               WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_TYPE = 'PROCEDURE'
                 AND ROUTINE_NAME IN ('sp_CreatePersonalIdentity','sp_CreateBoardContribution','sp_AdvanceBoardLevel',
                                      'sp_ProcessReinsertion','sp_RecordPayoutPaid','sp_PlaceInMatrix',
                                      'sp_AllocateSurplusToRiskFund')) AS CHAR)
    UNION ALL SELECT 'schema', 'audit_log append-only triggers', '2',
        CAST((SELECT COUNT(*) FROM information_schema.TRIGGERS
               WHERE TRIGGER_SCHEMA = DATABASE()
                 AND TRIGGER_NAME IN ('trg_audit_log_no_update','trg_audit_log_no_delete')) AS CHAR)

    -- -------------------------------------------- PRD §6 named indexes
    UNION ALL SELECT 'index', 'PRD §6 indexes present (18)', '18',
        CAST((SELECT COUNT(DISTINCT CONCAT(TABLE_NAME,'.',INDEX_NAME)) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE()
                 AND (TABLE_NAME, INDEX_NAME) IN (
                     ('personal_identity','uq_pi_phone'), ('personal_identity','uq_pi_govid'),
                     ('personal_identity','uq_pi_uuid'),  ('personal_identity','idx_pi_kyc'),
                     ('board_contribution','uq_bc_uuid'), ('board_contribution','uq_bc_referral'),
                     ('board_contribution','idx_bc_pi'),  ('board_contribution','idx_bc_upline'),
                     ('board_contribution','idx_bc_level_status'), ('board_contribution','idx_bc_matrix'),
                     ('payout_ledger','idx_pl_bc'), ('payout_ledger','idx_pl_pi'), ('payout_ledger','idx_pl_status'),
                     ('audit_log','idx_audit_entity'), ('audit_log','idx_audit_created'),
                     ('wallet_transaction','idx_wt_pi'),
                     ('personal_identity','uq_pi_email'), ('system_setting','uq_ss_key'))) AS CHAR)
    UNION ALL SELECT 'index', 'uq_pi_phone / uq_pi_govid / uq_bc_referral are UNIQUE', '3',
        CAST((SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
               WHERE TABLE_SCHEMA = DATABASE() AND NON_UNIQUE = 0
                 AND INDEX_NAME IN ('uq_pi_phone','uq_pi_govid','uq_bc_referral')) AS CHAR)

) AS checks;

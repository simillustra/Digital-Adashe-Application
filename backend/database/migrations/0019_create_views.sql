-- =============================================================================
-- 0019 · Views
-- PRD §3.1 – §3.7. SQL follows the PRD verbatim except where noted inline.
-- =============================================================================

-- 3.1 Member home screen: identity summary + all BCs with live status ---------
CREATE OR REPLACE VIEW v_member_dashboard AS
SELECT
    pi.Id                  AS PersonalIdentityId,
    pi.Uuid                AS PersonalIdentityUuid,
    pi.FullName,
    pi.Phone,
    pi.KycStatus,
    pi.WalletBalance,
    pi.TotalContributed,
    pi.TotalPayoutReceived,
    bc.Id                  AS BoardContributionId,
    bc.Uuid                AS BoardContributionUuid,
    bc.ReferralCode,
    bc.CycleNumber,
    bc.CurrentLevel,
    bc.BoardName,
    bc.Status              AS BcStatus,
    bc.ContributionStatus,
    bc.HasReferred,
    bc.TotalPartnersUnder,
    bc.CreatedAt           AS BcCreatedAt
FROM personal_identity pi
LEFT JOIN board_contribution bc
       ON bc.PersonalIdentityId = pi.Id AND bc.DeletedAt IS NULL
WHERE pi.DeletedAt IS NULL;

-- 3.2 Contribution + reinsertion status for a single BC -----------------------
CREATE OR REPLACE VIEW v_board_contribution_status AS
SELECT
    bc.Id                     AS BoardContributionId,
    bc.Uuid,
    bc.PersonalIdentityId,
    bc.CycleNumber,
    bc.CurrentLevel,
    bc.BoardName,
    bc.ContributionStatus,
    bc.ContributionReceivedAt,
    bc.Status,
    CASE
        WHEN bc.Status = 'REINSERTED' THEN 'COMPLETED_AND_REINSERTED'
        WHEN bc.CurrentLevel = 'L9'   THEN 'DUE_FOR_REINSERTION'
        ELSE 'IN_PROGRESS'
    END                       AS ReinsertionStatus,
    rl.NewBcId                AS ReinsertedToBcId,
    rl.FeeAmount              AS ReinsertionFee,
    rl.CreatedAt              AS ReinsertedAt
FROM board_contribution bc
LEFT JOIN reinsertion_log rl ON rl.OldBcId = bc.Id
WHERE bc.DeletedAt IS NULL;

-- 3.3 CEO / Network Admin overview of every matrix and its root ---------------
CREATE OR REPLACE VIEW v_network_summary AS
SELECT
    bm.Id                 AS MatrixId,
    bm.BoardType,
    bm.MatrixSize,
    bm.Status             AS MatrixStatus,
    bm.RootBcId,
    bc.ReferralCode       AS RootReferralCode,
    pi.FullName           AS RootMemberName,
    bc.CurrentLevel       AS RootLevel,
    bc.TotalPartnersUnder,
    bm.CreatedAt,
    bm.CompletedAt
FROM board_matrix bm
JOIN board_contribution bc ON bc.Id = bm.RootBcId
JOIN personal_identity  pi ON pi.Id = bc.PersonalIdentityId;

-- 3.4 Aggregated payouts per level ------------------------------------------
CREATE OR REPLACE VIEW v_payout_summary AS
SELECT
    Level,
    BoardName,
    COUNT(*)                                              AS MembersReached,
    SUM(GrossAmount)                                      AS TotalGross,
    SUM(ReinsertionFee)                                   AS TotalReinsertionFees,
    SUM(NetAmount)                                        AS TotalNet,
    SUM(CASE WHEN Status = 'PAID' THEN NetAmount ELSE 0 END) AS TotalPaid
FROM payout_ledger
GROUP BY Level, BoardName
ORDER BY Level;

-- 3.5 L2 referral-bonus eligibility -----------------------------------------
CREATE OR REPLACE VIEW v_referral_eligibility AS
SELECT
    bc.Id            AS BoardContributionId,
    bc.Uuid,
    pi.FullName,
    bc.HasReferred,
    bc.ReferralBonusPaid,
    bc.CurrentLevel,
    CASE
        WHEN bc.HasReferred = 1 AND bc.ReferralBonusPaid = 0
         AND bc.CurrentLevel IN ('L2','L3','L4','L5','L6','L7','L8','L9')
        THEN 1 ELSE 0
    END              AS IsEligibleNow,
    COUNT(re.Id)     AS TotalReferrals
FROM board_contribution bc
JOIN personal_identity pi ON pi.Id = bc.PersonalIdentityId
LEFT JOIN referral_event re ON re.ReferrerBcId = bc.Id
WHERE bc.DeletedAt IS NULL
GROUP BY bc.Id;

-- 3.6 Risk Management Fund balance ------------------------------------------
-- Deviation (null-safety only): CurrentBalance wrapped in COALESCE(…, 0) so an
-- empty ledger reports 0.00 instead of NULL.
CREATE OR REPLACE VIEW v_risk_fund_balance AS
SELECT
    COALESCE((SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1), 0.00) AS CurrentBalance,
    (SELECT COALESCE(SUM(Amount),0) FROM risk_fund_ledger WHERE Type = 'INFLOW')         AS TotalInflow,
    (SELECT COALESCE(SUM(Amount),0) FROM risk_fund_ledger WHERE Type = 'OUTFLOW')        AS TotalOutflow;

-- 3.7 Single-row KPI view for the CEO dashboard -----------------------------
-- Deviations (null-safety / consistency only):
--   * RiskFundBalance wrapped in outer COALESCE (PRD's inner COALESCE returns
--     NULL when the ledger is empty, because the subquery returns no row).
--   * VerifiedIdentities excludes soft-deleted rows, matching TotalIdentities.
CREATE OR REPLACE VIEW v_admin_dashboard_kpis AS
SELECT
    (SELECT COUNT(*) FROM personal_identity WHERE DeletedAt IS NULL)                          AS TotalIdentities,
    (SELECT COUNT(*) FROM personal_identity WHERE KycStatus = 'VERIFIED' AND DeletedAt IS NULL) AS VerifiedIdentities,
    (SELECT COUNT(*) FROM board_contribution WHERE Status = 'ACTIVE')                         AS ActiveBoardContributions,
    (SELECT COUNT(*) FROM board_matrix WHERE Status = 'OPEN')                                 AS OpenMatrices,
    (SELECT COALESCE(SUM(NetAmount),0) FROM payout_ledger WHERE Status = 'READY')             AS PendingPayouts,
    COALESCE((SELECT BalanceAfter FROM risk_fund_ledger ORDER BY Id DESC LIMIT 1), 0.00)      AS RiskFundBalance,
    (SELECT COUNT(*) FROM security_incident WHERE Status IN ('OPEN','INVESTIGATING'))         AS OpenIncidents;

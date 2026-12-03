<?php
declare(strict_types=1);

namespace Adashe\Application\Admin;

/**
 * Admin permission model (Admin Web PRD §2.2: "Permissions are fine-grained strings … Roles are bundles of
 * permissions … the API still enforces the same rules").
 *
 * The seven roles are fixed by the schema (admin_user.Role CHECK). Each permission lists the roles that hold
 * it; every admin route requires exactly one permission (RequirePermissionMiddleware).
 *
 * Sources, in order of precedence when they disagree (PHASE5_NOTES §3):
 *   1. an explicit sentence on the endpoint in the Detailed Endpoints PRD (e.g. force-advance
 *      "Only SUPER_ADMIN or NETWORK_ADMIN", batch-run "Only TREASURER / SUPER_ADMIN / CEO");
 *   2. the Detailed Endpoints PRD §10 role → endpoint matrix;
 *   3. the Admin Web PRD §2.1 role responsibilities (RISK_MANAGER and MEMBER_WELFARE, which §10 omits).
 */
final class Permissions
{
    public const SA = 'SUPER_ADMIN';
    public const CEO = 'CEO';
    public const NA = 'NETWORK_ADMIN';
    public const IO = 'IDENTITY_OFFICER';
    public const TR = 'TREASURER';
    public const RM = 'RISK_MANAGER';
    public const MW = 'MEMBER_WELFARE';

    /** @var array<string,array{roles:list<string>,group:string,description:string}> */
    public const MAP = [
        // Overview
        'dashboard.read'          => ['roles' => [self::SA, self::CEO, self::NA, self::TR], 'group' => 'Overview', 'description' => 'View the admin dashboard KPIs'],
        // Members (Detailed §5: "SUPER_ADMIN, CEO, IDENTITY_OFFICER")
        'identity.read'           => ['roles' => [self::SA, self::CEO, self::IO], 'group' => 'Members', 'description' => 'List and view personal identities (incl. bank details and next-of-kin)'],
        'identity.kyc.approve'    => ['roles' => [self::SA, self::CEO, self::IO], 'group' => 'Members', 'description' => 'Approve or reject KYC'],
        'identity.status.write'   => ['roles' => [self::SA, self::CEO, self::IO], 'group' => 'Members', 'description' => 'Suspend, close or re-activate a member account'],
        // Network (§10 "Force Advance / Matrices": CEO, Net.Admin, Super; force-advance text: SUPER_ADMIN or NETWORK_ADMIN only)
        'network.read'            => ['roles' => [self::SA, self::CEO, self::NA], 'group' => 'Network', 'description' => 'View board contributions and matrices'],
        'network.force_advance'   => ['roles' => [self::SA, self::NA], 'group' => 'Network', 'description' => 'Force-advance a board contribution (reason required, audited)'],
        // Finance
        'payout.read'             => ['roles' => [self::SA, self::CEO, self::TR], 'group' => 'Finance', 'description' => 'List payouts'],
        'payout.batch_run'        => ['roles' => [self::SA, self::CEO, self::TR], 'group' => 'Finance', 'description' => 'Move CALCULATED payouts to READY'],
        'payout.mark_paid'        => ['roles' => [self::SA, self::TR], 'group' => 'Finance', 'description' => 'Mark a READY payout PAID (credits the wallet)'],
        'report.finance'          => ['roles' => [self::SA, self::CEO, self::TR], 'group' => 'Finance', 'description' => 'Contribution, payout, reinsertion and referral reports'],
        // Risk & benefits
        'risk.read'               => ['roles' => [self::SA, self::CEO, self::RM], 'group' => 'Risk & Benefits', 'description' => 'View risk fund and risk claims'],
        'risk.write'              => ['roles' => [self::SA, self::CEO, self::RM], 'group' => 'Risk & Benefits', 'description' => 'Allocate to the risk fund and review risk claims'],
        'report.risk'             => ['roles' => [self::SA, self::CEO, self::RM], 'group' => 'Risk & Benefits', 'description' => 'Risk reports'],
        'benefit.read'            => ['roles' => [self::SA, self::CEO, self::MW], 'group' => 'Risk & Benefits', 'description' => 'View benefits catalogue and benefit claims'],
        'benefit.write'           => ['roles' => [self::SA, self::MW], 'group' => 'Risk & Benefits', 'description' => 'Create benefits and process benefit claims'],
        // Security (Admin Web §9: "Visible to CEO, Super Admin …")
        'security.read'           => ['roles' => [self::SA, self::CEO], 'group' => 'Security', 'description' => 'View security incidents'],
        'security.write'          => ['roles' => [self::SA, self::CEO], 'group' => 'Security', 'description' => 'Create and update security incidents'],
        'report.security'         => ['roles' => [self::SA, self::CEO], 'group' => 'Security', 'description' => 'Security reports'],
        // Teams (Admin Web §10: Super Admin; read-only matrix for CEO)
        'staff.read'              => ['roles' => [self::SA], 'group' => 'Teams', 'description' => 'List staff users'],
        'staff.write'             => ['roles' => [self::SA], 'group' => 'Teams', 'description' => 'Invite staff, assign roles, activate/deactivate, reset passwords'],
        'role.read'               => ['roles' => [self::SA, self::CEO], 'group' => 'Teams', 'description' => 'View the role → permission matrix'],
        // System (§10 "Settings / Force Actions": Super only)
        'audit.read'              => ['roles' => [self::SA, self::CEO], 'group' => 'System', 'description' => 'Search and export the audit log'],
        'settings.read'           => ['roles' => [self::SA], 'group' => 'System', 'description' => 'View system settings'],
        'settings.write'          => ['roles' => [self::SA], 'group' => 'System', 'description' => 'Change system settings'],
        'system.health_queue'     => ['roles' => [self::SA], 'group' => 'System', 'description' => 'View queue depths and failed jobs'],
    ];

    public static function allows(string $role, string $permission): bool
    {
        return in_array($role, self::MAP[$permission]['roles'] ?? [], true);
    }

    /** @return list<string> */
    public static function forRole(string $role): array
    {
        return array_values(array_keys(array_filter(self::MAP, fn($p) => in_array($role, $p['roles'], true))));
    }

    /** @return list<array{Role:string,PermissionCount:int,Permissions:list<string>}> */
    public static function matrix(): array
    {
        return array_map(fn(string $role) => [
            'Role' => $role,
            'PermissionCount' => count(self::forRole($role)),
            'Permissions' => self::forRole($role),
        ], AdminContext::ROLES);
    }
}

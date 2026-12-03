import type { Permission } from './api/types';

export interface NavItem {
  label: string;
  icon: string;
  route: string;
  permission: Permission;
}
export interface NavSection {
  title: string;
  items: NavItem[];
}

/**
 * Sidebar (Admin Web PRD §3.3) — only the modules built in Phase 6. Each item needs one permission from
 * GET /admin/auth/me; items the role lacks are not rendered at all (Interaction States §5 "hidden preferred"),
 * and empty sections disappear. The routes carry the same permission in a guard.
 */
export const NAV: NavSection[] = [
  { title: 'Overview', items: [{ label: 'Dashboard', icon: 'mdi-view-dashboard-outline', route: '/dashboard', permission: 'dashboard.read' }] },
  {
    title: 'Members',
    items: [
      { label: 'Personal Identities', icon: 'mdi-account-multiple-outline', route: '/identities', permission: 'identity.read' },
      { label: 'KYC Queue', icon: 'mdi-card-account-details-outline', route: '/kyc-queue', permission: 'identity.read' },
      { label: 'Board Contributions', icon: 'mdi-sitemap-outline', route: '/board-contributions', permission: 'network.read' },
    ],
  },
  { title: 'Finance', items: [{ label: 'Payouts', icon: 'mdi-cash-multiple', route: '/payouts', permission: 'payout.read' }] },
  { title: 'Teams', items: [{ label: 'Staff Users', icon: 'mdi-account-tie-outline', route: '/staff', permission: 'staff.read' }] },
  { title: 'System', items: [{ label: 'Audit Log', icon: 'mdi-history', route: '/audit-log', permission: 'audit.read' }] },
];

export function visibleNav(can: (p: Permission) => boolean): NavSection[] {
  return NAV.map(s => ({ ...s, items: s.items.filter(i => can(i.permission)) })).filter(s => s.items.length > 0);
}

/** Where to land after login: the first module the role may open, else the welcome page. */
export function homeRoute(can: (p: Permission) => boolean): string {
  return visibleNav(can)[0]?.items[0]?.route ?? '/welcome';
}

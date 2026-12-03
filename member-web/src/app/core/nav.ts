/** Primary navigation (Web PRD §3.2 — same items in the sidebar and the bottom tab bar; short labels per addendum §2.2). */
export interface NavItem { label: string; short: string; route: string; icon: string; iconActive: string; testid: string }

export const NAV: readonly NavItem[] = [
  { label: 'Dashboard', short: 'Home', route: '/app/dashboard', icon: 'mdi-view-dashboard-outline', iconActive: 'mdi-view-dashboard', testid: 'nav-dashboard' },
  { label: 'My Boards', short: 'Boards', route: '/app/boards', icon: 'mdi-account-group-outline', iconActive: 'mdi-account-group', testid: 'nav-boards' },
  { label: 'Wallet', short: 'Wallet', route: '/app/wallet', icon: 'mdi-wallet-outline', iconActive: 'mdi-wallet', testid: 'nav-wallet' },
  { label: 'Payouts', short: 'Payouts', route: '/app/payouts', icon: 'mdi-cash-multiple', iconActive: 'mdi-cash-multiple', testid: 'nav-payouts' },
  { label: 'Benefits', short: 'Benefits', route: '/app/benefits', icon: 'mdi-gift-outline', iconActive: 'mdi-gift', testid: 'nav-benefits' },
  { label: 'Notifications', short: 'Alerts', route: '/app/notifications', icon: 'mdi-bell-outline', iconActive: 'mdi-bell', testid: 'nav-notifications' },
  { label: 'Profile', short: 'Profile', route: '/app/profile', icon: 'mdi-account-circle-outline', iconActive: 'mdi-account-circle', testid: 'nav-profile' },
];

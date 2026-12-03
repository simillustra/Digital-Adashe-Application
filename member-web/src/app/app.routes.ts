import { Routes } from '@angular/router';
import { authGuard, guestGuard } from './core/auth/guards';

/** Web PRD §3.1 information architecture. Every /app/* route needs a session (redirect to /login with returnUrl). */
export const routes: Routes = [
  { path: '', pathMatch: 'full', loadComponent: () => import('./features/public/landing').then(m => m.Landing), title: 'Digital Adashe Cooperative' },
  { path: 'about', loadComponent: () => import('./features/public/landing').then(m => m.Landing), data: { anchor: 'about' }, title: 'About · Digital Adashe' },
  { path: 'how-it-works', loadComponent: () => import('./features/public/landing').then(m => m.Landing), data: { anchor: 'how-it-works' }, title: 'How it works · Digital Adashe' },
  { path: 'login', canActivate: [guestGuard], loadComponent: () => import('./features/auth/login').then(m => m.Login), title: 'Sign in · Digital Adashe' },
  { path: 'register', canActivate: [guestGuard], loadComponent: () => import('./features/auth/register').then(m => m.Register), title: 'Join · Digital Adashe' },
  { path: 'forgot-password', loadComponent: () => import('./features/auth/forgot-password').then(m => m.ForgotPassword), title: 'Forgot password · Digital Adashe' },
  { path: 'reset-password', loadComponent: () => import('./features/auth/reset-password').then(m => m.ResetPassword), title: 'Reset password · Digital Adashe' },
  {
    path: 'app',
    canActivate: [authGuard],
    canActivateChild: [authGuard],
    loadComponent: () => import('./core/layout/shell').then(m => m.Shell),
    children: [
      { path: '', pathMatch: 'full', redirectTo: 'dashboard' },
      { path: 'dashboard', loadComponent: () => import('./features/dashboard/dashboard').then(m => m.Dashboard), data: { title: 'Dashboard' }, title: 'Dashboard · Digital Adashe' },
      { path: 'boards', loadComponent: () => import('./features/boards/boards').then(m => m.Boards), data: { title: 'My Boards' }, title: 'My Boards · Digital Adashe' },
      { path: 'boards/:uuid', loadComponent: () => import('./features/boards/board-detail').then(m => m.BoardDetail), data: { title: 'Board' }, title: 'Board · Digital Adashe' },
      { path: 'wallet', loadComponent: () => import('./features/wallet/wallet').then(m => m.Wallet), data: { title: 'Wallet' }, title: 'Wallet · Digital Adashe' },
      { path: 'payouts', loadComponent: () => import('./features/payouts/payouts').then(m => m.Payouts), data: { title: 'Payouts' }, title: 'Payouts · Digital Adashe' },
      { path: 'referrals', loadComponent: () => import('./features/referrals/referrals').then(m => m.Referrals), data: { title: 'Referrals' }, title: 'Referrals · Digital Adashe' },
      { path: 'benefits', loadComponent: () => import('./features/benefits/benefits').then(m => m.Benefits), data: { title: 'Benefits' }, title: 'Benefits · Digital Adashe' },
      { path: 'notifications', loadComponent: () => import('./features/notifications/notifications').then(m => m.Notifications), data: { title: 'Notifications' }, title: 'Notifications · Digital Adashe' },
      { path: 'profile', loadComponent: () => import('./features/profile/profile').then(m => m.Profile), data: { title: 'Profile' }, title: 'Profile · Digital Adashe' },
      { path: '**', loadComponent: () => import('./features/misc/not-found').then(m => m.NotFound), data: { title: 'Not found' } },
    ],
  },
  { path: '**', redirectTo: '' },
];

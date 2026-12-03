import { inject } from '@angular/core';
import { Router, Routes } from '@angular/router';
import { AuthService } from './core/auth/auth.service';
import { authGuard, guestGuard, permissionGuard } from './core/auth/guards';
import { Shell } from './core/layout/shell';
import { homeRoute } from './core/nav';

/**
 * Every page is lazy-loaded and guarded by the same permission the API requires for its data, so a role never
 * reaches a page whose calls would all be refused (it gets the "no permission" page instead).
 */
export const routes: Routes = [
  { path: 'login', canActivate: [guestGuard], title: 'Sign in · Adashe Admin', loadComponent: () => import('./features/auth/login').then(m => m.Login) },
  { path: 'change-password', canActivate: [authGuard], title: 'Change password · Adashe Admin', loadComponent: () => import('./features/auth/change-password').then(m => m.ChangePassword) },
  {
    path: '',
    component: Shell,
    canActivate: [authGuard],
    children: [
      { path: '', pathMatch: 'full', redirectTo: () => { const a = inject(AuthService); return inject(Router).parseUrl(homeRoute(p => a.can(p))); } },
      { path: 'dashboard', title: 'Dashboard · Adashe Admin', canActivate: [permissionGuard('dashboard.read')], loadComponent: () => import('./features/dashboard/dashboard').then(m => m.Dashboard) },
      { path: 'identities', title: 'Personal Identities · Adashe Admin', canActivate: [permissionGuard('identity.read')], loadComponent: () => import('./features/identities/identities').then(m => m.Identities) },
      { path: 'identities/:uuid', title: 'Identity · Adashe Admin', canActivate: [permissionGuard('identity.read')], loadComponent: () => import('./features/identities/identity-detail').then(m => m.IdentityDetail) },
      { path: 'kyc-queue', title: 'KYC Queue · Adashe Admin', data: { queue: true }, canActivate: [permissionGuard('identity.read')], loadComponent: () => import('./features/identities/identities').then(m => m.Identities) },
      { path: 'board-contributions', title: 'Board Contributions · Adashe Admin', canActivate: [permissionGuard('network.read')], loadComponent: () => import('./features/board-contributions/board-contributions').then(m => m.BoardContributions) },
      { path: 'board-contributions/:uuid', title: 'Board Contribution · Adashe Admin', canActivate: [permissionGuard('network.read')], loadComponent: () => import('./features/board-contributions/bc-detail').then(m => m.BcDetail) },
      { path: 'payouts', title: 'Payouts · Adashe Admin', canActivate: [permissionGuard('payout.read')], loadComponent: () => import('./features/payouts/payouts').then(m => m.Payouts) },
      { path: 'audit-log', title: 'Audit Log · Adashe Admin', canActivate: [permissionGuard('audit.read')], loadComponent: () => import('./features/audit-log/audit-log').then(m => m.AuditLog) },
      { path: 'staff', title: 'Staff Users · Adashe Admin', canActivate: [permissionGuard('staff.read')], loadComponent: () => import('./features/staff/staff').then(m => m.Staff) },
      { path: 'welcome', title: 'Welcome · Adashe Admin', loadComponent: () => import('./features/misc/pages').then(m => m.Welcome) },
      { path: 'forbidden', title: 'No permission · Adashe Admin', loadComponent: () => import('./features/misc/pages').then(m => m.Forbidden) },
      { path: '**', title: 'Not found · Adashe Admin', loadComponent: () => import('./features/misc/pages').then(m => m.NotFound) },
    ],
  },
];

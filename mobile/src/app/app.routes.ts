import { Routes } from '@angular/router';
import { authGuard, guestGuard, startGuard } from './core/auth/guards';

export const routes: Routes = [
  { path: '', pathMatch: 'full', canActivate: [startGuard], children: [] },
  { path: 'welcome', canActivate: [guestGuard], loadComponent: () => import('./pages/auth/welcome').then(m => m.Welcome) },
  { path: 'login', canActivate: [guestGuard], loadComponent: () => import('./pages/auth/login').then(m => m.Login) },
  { path: 'register', canActivate: [guestGuard], loadComponent: () => import('./pages/auth/register').then(m => m.Register) },
  { path: 'forgot-password', canActivate: [guestGuard], loadComponent: () => import('./pages/auth/forgot-password').then(m => m.ForgotPassword) },
  { path: 'lock', loadComponent: () => import('./pages/auth/lock').then(m => m.Lock) },
  {
    path: 'tabs',
    canActivate: [authGuard],
    loadComponent: () => import('./pages/tabs/tabs').then(m => m.Tabs),
    children: [
      { path: 'home', loadComponent: () => import('./pages/home/home').then(m => m.Home) },
      { path: 'boards', loadComponent: () => import('./pages/boards/boards').then(m => m.Boards) },
      { path: 'boards/:uuid', loadComponent: () => import('./pages/boards/board-detail').then(m => m.BoardDetail) },
      { path: 'wallet', loadComponent: () => import('./pages/wallet/wallet').then(m => m.Wallet) },
      { path: 'benefits', loadComponent: () => import('./pages/benefits/benefits').then(m => m.Benefits) },
      { path: 'profile', loadComponent: () => import('./pages/profile/profile').then(m => m.Profile) },
      { path: 'profile/notifications', loadComponent: () => import('./pages/profile/notifications').then(m => m.Notifications) },
      { path: 'profile/edit', loadComponent: () => import('./pages/profile/edit-profile').then(m => m.EditProfile) },
      { path: 'profile/bank', loadComponent: () => import('./pages/profile/bank-details').then(m => m.BankDetails) },
      { path: 'profile/password', loadComponent: () => import('./pages/profile/change-password').then(m => m.ChangePassword) },
      { path: 'profile/about', loadComponent: () => import('./pages/profile/about').then(m => m.About) },
      { path: '', pathMatch: 'full', redirectTo: 'home' },
    ],
  },
  { path: '**', redirectTo: '' },
];

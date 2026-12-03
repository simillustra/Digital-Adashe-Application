import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import type { Permission } from '../api/types';
import { AuthService } from './auth.service';

/** Logged in (and password changed, unless we are going to the change-password screen). */
export const authGuard: CanActivateFn = (_route, state) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (!auth.isLoggedIn()) {
    return router.createUrlTree(['/login'], { queryParams: state.url !== '/' ? { returnUrl: state.url } : {} });
  }
  if (auth.mustChangePassword() && state.url !== '/change-password') {
    return router.createUrlTree(['/change-password']);
  }
  return true;
};

/** Route needs a permission → otherwise the "You don't have permission" page (Interaction States §7.5). */
export function permissionGuard(permission: Permission): CanActivateFn {
  return () => {
    const auth = inject(AuthService);
    return auth.can(permission) ? true : inject(Router).createUrlTree(['/forbidden']);
  };
}

export const guestGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  return auth.isLoggedIn() ? inject(Router).createUrlTree(['/']) : true;
};

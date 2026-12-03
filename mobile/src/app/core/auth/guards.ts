import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { PREFERENCES } from '../native/plugins';
import { AuthService } from './auth.service';

/** Tabs need a session; a stored session behind biometrics goes to the lock screen first. */
export const authGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (auth.locked()) {
    return router.createUrlTree(['/lock']);
  }
  return auth.isLoggedIn() ? true : router.createUrlTree(['/login']);
};

/** Login / register / welcome: already signed in → Home. */
export const guestGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (auth.locked()) {
    return router.createUrlTree(['/lock']);
  }
  return auth.isLoggedIn() ? router.createUrlTree(['/tabs/home']) : true;
};

/** App start: welcome carousel on the very first launch (Mobile PRD §4.7), then login / lock / Home. */
export const startGuard: CanActivateFn = async () => {
  const auth = inject(AuthService);
  const router = inject(Router);
  if (auth.locked()) {
    return router.createUrlTree(['/lock']);
  }
  if (auth.isLoggedIn()) {
    return router.createUrlTree(['/tabs/home']);
  }
  const seen = (await inject(PREFERENCES).get({ key: 'welcomeSeen' })).value === '1';
  return router.createUrlTree([seen ? '/login' : '/welcome']);
};

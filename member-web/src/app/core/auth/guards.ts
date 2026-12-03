import { inject } from '@angular/core';
import { CanActivateFn, Router } from '@angular/router';
import { AuthService } from './auth.service';

/** Every /app/* route needs a session; otherwise /login with returnUrl (Web PRD §3.1 "Auth Guard"). */
export const authGuard: CanActivateFn = (_route, state) => {
  const auth = inject(AuthService);
  return auth.isLoggedIn() ? true : inject(Router).createUrlTree(['/login'], { queryParams: { returnUrl: state.url } });
};

/** Login / register pages: already signed in → dashboard. */
export const guestGuard: CanActivateFn = () => {
  const auth = inject(AuthService);
  return auth.isLoggedIn() ? inject(Router).createUrlTree(['/app/dashboard']) : true;
};

/** Only same-app, in-app paths are accepted as a returnUrl (no open redirect). */
export function safeReturnUrl(raw: string | null | undefined): string {
  return raw && /^\/app(\/[\w\-/?=&%.]*)?$/.test(raw) && !raw.startsWith('//') ? raw : '/app/dashboard';
}

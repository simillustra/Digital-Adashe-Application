import { HttpErrorResponse, HttpInterceptorFn, HttpRequest } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, switchMap, throwError } from 'rxjs';
import { AuthService } from './auth.service';

const PUBLIC = ['/api/v1/admin/auth/login', '/api/v1/admin/auth/refresh'];

/**
 * Adds the admin bearer token; on 401 refreshes once (rotating the refresh token) and retries;
 * if that fails the session is over → login. 403 PASSWORD_CHANGE_REQUIRED → change-password screen.
 */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  const isPublic = PUBLIC.some(p => req.url.endsWith(p));
  const withToken = (r: HttpRequest<unknown>, token: string | null) =>
    token && !isPublic ? r.clone({ setHeaders: { Authorization: `Bearer ${token}` } }) : r;

  return next(withToken(req, auth.accessToken())).pipe(
    catchError((err: unknown) => {
      if (!(err instanceof HttpErrorResponse) || isPublic) {
        return throwError(() => err);
      }
      if (err.status === 401 && auth.hasStoredSession() && !req.headers.has('X-Retried')) {
        return auth.refreshAccessToken().pipe(
          switchMap(token => next(withToken(req.clone({ setHeaders: { 'X-Retried': '1' } }), token))),
          catchError(e => {
            auth.expire(router.url);
            return throwError(() => e);
          }),
        );
      }
      if (err.status === 401) {
        auth.expire(router.url);
      } else if (err.status === 403 && err.error?.error?.code === 'PASSWORD_CHANGE_REQUIRED') {
        void router.navigateByUrl('/change-password');
      }
      return throwError(() => err);
    }),
  );
};

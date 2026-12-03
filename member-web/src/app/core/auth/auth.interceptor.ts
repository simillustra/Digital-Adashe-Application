import { HttpErrorResponse, HttpInterceptorFn, HttpRequest } from '@angular/common/http';
import { inject } from '@angular/core';
import { Router } from '@angular/router';
import { catchError, switchMap, throwError } from 'rxjs';
import { ERROR_HANDLED } from '../api/http-context';
import { apiFailure } from '../ui/api-error';
import { SwalService } from '../ui/swal.service';
import { AuthService } from './auth.service';

/** Endpoints that never carry the bearer token and whose errors the auth forms show themselves. */
const PUBLIC = ['/api/v1/auth/login', '/api/v1/auth/register', '/api/v1/auth/refresh', '/api/v1/auth/password/forgot', '/api/v1/auth/password/reset'];

/**
 * - adds the member bearer token (never to the public auth endpoints);
 * - 401 → refresh once (rotating the refresh token) and retry; if that fails, the session is over → /login (silently);
 * - any other failure of a state-changing request the caller doesn't handle itself → the PRD's SweetAlert2 error
 *   (Web PRD §5.1 "Error from API interceptor", §5.2 "except 401 which redirects silently"). Validation errors (422) and
 *   reads are shown inline by the page.
 */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(AuthService);
  const router = inject(Router);
  const swal = inject(SwalService);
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
        // a request still in flight when the member signed out comes back 401: they are already signed out
        if (auth.isLoggedIn()) {
          auth.expire(router.url);
        }
      } else if (req.method !== 'GET' && err.status !== 422 && !req.context.get(ERROR_HANDLED)) {
        void swal.error(apiFailure(err));
      }
      return throwError(() => err);
    }),
  );
};

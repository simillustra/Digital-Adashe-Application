import { HttpErrorResponse, HttpInterceptorFn, HttpRequest } from '@angular/common/http';
import { inject } from '@angular/core';
import { catchError, switchMap, throwError } from 'rxjs';
import { ERROR_HANDLED } from '../api/http-context';
import { NetworkService, OFFLINE_MESSAGE } from '../native/network.service';
import { apiFailure } from '../ui/api-error';
import { SwalService } from '../ui/swal.service';
import { AuthService } from './auth.service';

const PUBLIC = ['/api/v1/auth/login', '/api/v1/auth/register', '/api/v1/auth/refresh', '/api/v1/auth/password/forgot', '/api/v1/auth/password/reset'];

/**
 * - bearer token on member calls (never on the public auth endpoints);
 * - offline: state-changing calls are refused before they leave the device (Mobile PRD §4.4);
 * - 401 → one shared refresh, then retry once; refresh rejected → the session is over → login;
 * - other failures of state-changing calls the caller doesn't show itself → SweetAlert2 error + error haptic is up to
 *   the caller; the interceptor shows the dialog (Mobile PRD §4.3).
 */
export const authInterceptor: HttpInterceptorFn = (req, next) => {
  const auth = inject(AuthService);
  const swal = inject(SwalService);
  const network = inject(NetworkService);
  const isPublic = PUBLIC.some(p => req.url.endsWith(p));
  const withToken = (r: HttpRequest<unknown>, token: string | null) =>
    token && !isPublic ? r.clone({ setHeaders: { Authorization: `Bearer ${token}` } }) : r;

  if (req.method !== 'GET' && !network.online()) {
    const offline = new HttpErrorResponse({ status: 0, statusText: 'Offline', url: req.url, error: { error: { code: 'OFFLINE', message: OFFLINE_MESSAGE } } });
    if (!req.context.get(ERROR_HANDLED) && !isPublic) {
      void swal.error(apiFailure(offline), 'You are offline');
    }
    return throwError(() => offline);
  }

  return next(withToken(req, auth.accessToken())).pipe(
    catchError((err: unknown) => {
      if (!(err instanceof HttpErrorResponse) || isPublic) {
        return throwError(() => err);
      }
      if (err.status === 401 && auth.hasSession() && !req.headers.has('X-Retried')) {
        return auth.refreshAccessToken().pipe(
          switchMap(token => next(withToken(req.clone({ setHeaders: { 'X-Retried': '1' } }), token))),
          catchError(e => {
            if (!(e instanceof HttpErrorResponse && e.status === 0)) {
              void auth.expire();
            }
            return throwError(() => e);
          }),
        );
      }
      if (err.status === 401) {
        if (auth.isLoggedIn()) {
          void auth.expire();
        }
      } else if (req.method !== 'GET' && err.status !== 422 && !req.context.get(ERROR_HANDLED)) {
        void swal.error(apiFailure(err));
      }
      return throwError(() => err);
    }),
  );
};

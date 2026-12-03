import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { Observable, finalize, firstValueFrom, map, shareReplay, tap } from 'rxjs';
import { AdminApi } from '../api/admin-api';
import type { AdminMe, AdminTokenPair, Permission } from '../api/types';

const REFRESH_KEY = 'da.admin.rt';

/**
 * Staff session.
 *  - access token (15 min): memory only;
 *  - refresh token (30 days, single use, rotated on every refresh): sessionStorage, so a page reload keeps the
 *    session but closing the tab ends it (PHASE6_NOTES §3);
 *  - profile + permissions: GET /admin/auth/me — the server's list is the only source of what the UI shows.
 */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly api = inject(AdminApi);
  private readonly router = inject(Router);

  private readonly access = signal<string | null>(null);
  readonly me = signal<AdminMe | null>(null);
  readonly isLoggedIn = computed(() => this.me() !== null && this.access() !== null);
  readonly mustChangePassword = computed(() => this.me()?.MustChangePassword === true);
  readonly permissions = computed(() => new Set<Permission>(this.me()?.Permissions ?? []));

  private refreshing$: Observable<string> | null = null;

  accessToken(): string | null {
    return this.access();
  }

  can(permission: Permission): boolean {
    return this.permissions().has(permission);
  }

  canAny(permissions: readonly Permission[]): boolean {
    return permissions.some(p => this.can(p));
  }

  /** App start: resume a session from the stored refresh token, if any. Never throws. */
  async restore(): Promise<void> {
    if (!this.storedRefresh()) {
      return;
    }
    try {
      await firstValueFrom(this.refreshAccessToken());
      this.me.set(await firstValueFrom(this.api.me()));
    } catch {
      this.clear();
    }
  }

  async login(email: string, password: string): Promise<AdminMe> {
    const r = await firstValueFrom(this.api.login(email, password));
    this.store(r);
    const me = await firstValueFrom(this.api.me());
    this.me.set(me);
    return me;
  }

  async reloadProfile(): Promise<void> {
    this.me.set(await firstValueFrom(this.api.me()));
  }

  /** One refresh at a time: concurrent 401s share the same request (refresh tokens are single use). */
  refreshAccessToken(): Observable<string> {
    const rt = this.storedRefresh();
    if (!rt) {
      throw new Error('No refresh token');
    }
    if (!this.refreshing$) {
      this.refreshing$ = this.api.refresh(rt).pipe(
        tap(pair => this.store(pair)),
        map(pair => pair.AccessToken),
        finalize(() => (this.refreshing$ = null)),
        shareReplay(1),
      );
    }
    return this.refreshing$;
  }

  async logout(): Promise<void> {
    try {
      if (this.access()) {
        await firstValueFrom(this.api.logout());
      }
    } catch {
      /* session may already be gone — clear locally anyway */
    }
    this.clear();
    await this.router.navigateByUrl('/login');
  }

  /** Session is over (expired / revoked / deactivated): forget it and go to login. */
  expire(returnUrl?: string): void {
    this.clear();
    void this.router.navigate(['/login'], { queryParams: returnUrl && returnUrl !== '/' ? { returnUrl, expired: 1 } : { expired: 1 } });
  }

  hasStoredSession(): boolean {
    return this.storedRefresh() !== null;
  }

  private store(pair: Pick<AdminTokenPair, 'AccessToken' | 'RefreshToken'>): void {
    this.access.set(pair.AccessToken ?? null);
    try {
      sessionStorage.setItem(REFRESH_KEY, pair.RefreshToken ?? '');
    } catch {
      /* storage unavailable (private mode): session lasts until reload */
    }
  }

  private storedRefresh(): string | null {
    try {
      return sessionStorage.getItem(REFRESH_KEY) || null;
    } catch {
      return null;
    }
  }

  private clear(): void {
    this.access.set(null);
    this.me.set(null);
    try {
      sessionStorage.removeItem(REFRESH_KEY);
    } catch {
      /* ignore */
    }
  }
}


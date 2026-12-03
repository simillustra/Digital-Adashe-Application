import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { Observable, finalize, firstValueFrom, map, shareReplay, tap } from 'rxjs';
import { MemberApi } from '../api/member-api';
import type { Me, RegisterRequest, TokenPair } from '../api/types';

const REFRESH_KEY = 'da.member.rt';

/**
 * Member session (Web PRD §3.1 auth guard; API-First PRD: access JWT 15 min + refresh 30 d, rotated on every use).
 *  - access token: memory only (never in storage, never in a URL);
 *  - refresh token: sessionStorage — a reload keeps the session, closing the tab ends it (PHASE7_NOTES §4);
 *  - the member summary (WalletBalance, KycStatus, …) always comes from GET /auth/me.
 */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);

  private readonly access = signal<string | null>(null);
  readonly me = signal<Me | null>(null);
  readonly isLoggedIn = computed(() => this.me() !== null && this.access() !== null);
  readonly firstName = computed(() => (this.me()?.FullName ?? '').split(' ')[0] ?? '');

  private refreshing$: Observable<string> | null = null;

  accessToken(): string | null {
    return this.access();
  }

  /** App start: resume a session from the stored refresh token, if any. Never throws. */
  async restore(): Promise<void> {
    if (!this.storedRefresh()) {
      return;
    }
    try {
      await firstValueFrom(this.refreshAccessToken());
      await this.reloadMe();
    } catch {
      this.clear();
    }
  }

  async login(phone: string, password: string): Promise<Me> {
    this.store(await firstValueFrom(this.api.login(phone, password)));
    return this.reloadMe();
  }

  async register(body: RegisterRequest): Promise<Me> {
    this.store(await firstValueFrom(this.api.register(body)));
    return this.reloadMe();
  }

  /** Refresh the member summary (after a payout, a new BC, a profile change …). */
  async reloadMe(): Promise<Me> {
    const me = await firstValueFrom(this.api.authMe());
    this.me.set(me);
    return me;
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
      /* the session may already be gone — clear locally anyway */
    }
    this.clear();
    await this.router.navigateByUrl('/login');
  }

  /** The session is over (expired / revoked / suspended): forget it and go to login with a returnUrl. */
  expire(returnUrl?: string): void {
    this.clear();
    void this.router.navigate(['/login'], { queryParams: returnUrl && returnUrl.startsWith('/app') ? { returnUrl, expired: 1 } : { expired: 1 } });
  }

  hasStoredSession(): boolean {
    return this.storedRefresh() !== null;
  }

  private store(pair: Pick<TokenPair, 'AccessToken' | 'RefreshToken'>): void {
    this.access.set(pair.AccessToken ?? null);
    try {
      sessionStorage.setItem(REFRESH_KEY, pair.RefreshToken ?? '');
    } catch {
      /* storage unavailable (private mode): the session lasts until reload */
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

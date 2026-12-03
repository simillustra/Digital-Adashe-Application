import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, computed, inject, signal } from '@angular/core';
import { Router } from '@angular/router';
import { Observable, defer, finalize, firstValueFrom, map, shareReplay, tap } from 'rxjs';
import { MemberApi } from '../api/member-api';
import type { Me, RegisterRequest, TokenPair } from '../api/types';
import { DashboardCache } from '../native/dashboard-cache';
import { SecureStore } from '../native/secure-store';

/**
 * Member session on the device (Mobile PRD §4.5; API-First PRD: access JWT ~15 min, refresh ~30 d, rotated on every use):
 *  - access token: memory only;
 *  - refresh token: secure storage (Keychain / Keystore — SecureStore), rotated on every refresh;
 *  - "unlock with biometrics": when enabled, a stored session is resumed only after a successful biometric check (LockPage);
 *  - offline start: the stored session is kept and the last dashboard is shown read-only (no token is thrown away for
 *    want of a network);
 *  - logout: server logout when possible, then EVERYTHING in secure storage is cleared and the app returns to login.
 */
@Injectable({ providedIn: 'root' })
export class AuthService {
  private readonly api = inject(MemberApi);
  private readonly router = inject(Router);
  private readonly store = inject(SecureStore);
  private readonly cache = inject(DashboardCache);

  private readonly access = signal<string | null>(null);
  private refreshToken: string | null = null;
  readonly me = signal<Me | null>(null);
  /** Session restored from storage but the server could not be reached: read-only, cached data. */
  readonly offlineSession = signal(false);
  /** A stored session waits for the biometric check. */
  readonly locked = signal(false);
  readonly isLoggedIn = computed(() => this.me() !== null && (this.access() !== null || this.offlineSession()));
  readonly firstName = computed(() => (this.me()?.FullName ?? '').split(' ')[0] ?? '');
  private refreshing$: Observable<string> | null = null;

  accessToken(): string | null {
    return this.access();
  }

  hasSession(): boolean {
    return this.refreshToken !== null;
  }

  /** App start. Never throws. */
  async restore(): Promise<void> {
    this.refreshToken = await this.store.get<string>('refreshToken').catch(() => null);
    if (!this.refreshToken) {
      return;
    }
    if (await this.store.get<boolean>('biometricEnabled').catch(() => false)) {
      this.locked.set(true);          // LockPage asks for the biometric check, then calls resume()
      return;
    }
    await this.resume();
  }

  /** Resume the stored session (after the biometric check when it is enabled). */
  async resume(): Promise<boolean> {
    this.locked.set(false);
    try {
      await firstValueFrom(this.refreshAccessToken());
      await this.reloadMe();
      this.offlineSession.set(false);
      return true;
    } catch (e) {
      if (e instanceof HttpErrorResponse && e.status === 0) {
        // no network: keep the session, show the cached dashboard read-only (Mobile PRD §4.4)
        const cached = await this.cache.load();
        if (cached) {
          this.me.set(cached.me);
          this.offlineSession.set(true);
          return true;
        }
        return false;
      }
      await this.clearLocal();        // refresh token rejected / revoked: the session is over
      return false;
    }
  }

  async login(phone: string, password: string): Promise<Me> {
    await this.storePair(await firstValueFrom(this.api.login(phone, password)));
    return this.reloadMe();
  }

  async register(body: RegisterRequest): Promise<Me> {
    await this.storePair(await firstValueFrom(this.api.register(body)));
    return this.reloadMe();
  }

  async reloadMe(): Promise<Me> {
    const me = await firstValueFrom(this.api.authMe());
    this.me.set(me);
    this.offlineSession.set(false);
    return me;
  }

  /** One refresh at a time: refresh tokens are single use, concurrent 401s share the same request. */
  refreshAccessToken(): Observable<string> {
    if (!this.refreshing$) {
      this.refreshing$ = defer(() => {
        if (!this.refreshToken) {
          throw new Error('No session');
        }
        return this.api.refresh(this.refreshToken);
      }).pipe(
        tap(pair => void this.storePair(pair)),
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
      /* offline / already revoked: clear locally anyway */
    }
    await this.store.clear();         // tokens, biometric flag, cached dashboard, push token
    this.reset();
    await this.router.navigateByUrl('/login', { replaceUrl: true });
  }

  /** The server ended the session (refresh rejected, account suspended…). */
  async expire(): Promise<void> {
    await this.clearLocal();
    await this.router.navigate(['/login'], { queryParams: { expired: 1 }, replaceUrl: true });
  }

  private async storePair(pair: Pick<TokenPair, 'AccessToken' | 'RefreshToken'>): Promise<void> {
    this.access.set(pair.AccessToken ?? null);
    this.refreshToken = pair.RefreshToken ?? null;
    await this.store.set('refreshToken', this.refreshToken);
  }

  private async clearLocal(): Promise<void> {
    await this.store.clear().catch(() => undefined);
    this.reset();
  }

  private reset(): void {
    this.access.set(null);
    this.refreshToken = null;
    this.me.set(null);
    this.offlineSession.set(false);
    this.locked.set(false);
  }
}

import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';
import { environment } from '../../../environments/environment';
import { handled } from './http-context';
import type * as T from './types';

/** Query values → HttpParams, dropping empty values (so "All" filters send nothing). */
export function toParams(q: Record<string, string | number | boolean | null | undefined>): HttpParams {
  let p = new HttpParams();
  for (const [k, v] of Object.entries(q)) {
    if (v !== null && v !== undefined && v !== '') {
      p = p.set(k, String(v));
    }
  }
  return p;
}

const enc = encodeURIComponent;

/**
 * One method per contract operation the member web uses. Paths, bodies and results are typed from the generated
 * schema (types.ts); nothing here computes or decides anything — the server does.
 */
@Injectable({ providedIn: 'root' })
export class MemberApi {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiBaseUrl}/api/v1`;

  // ---- auth (Detailed Endpoints PRD §2)
  register(body: T.RegisterRequest): Observable<T.RegisterResult> {
    return this.http.post<{ data: T.RegisterResult }>(`${this.base}/auth/register`, body).pipe(map(r => r.data));
  }
  login(phone: string, password: string): Observable<T.LoginResult> {
    return this.http.post<{ data: T.LoginResult }>(`${this.base}/auth/login`, { Phone: phone, Password: password }).pipe(map(r => r.data));
  }
  refresh(refreshToken: string): Observable<T.TokenPair> {
    return this.http.post<{ data: T.TokenPair }>(`${this.base}/auth/refresh`, { RefreshToken: refreshToken }).pipe(map(r => r.data));
  }
  logout(): Observable<void> {
    return this.http.post<void>(`${this.base}/auth/logout`, {}, { context: handled() });
  }
  forgotPassword(phone: string): Observable<string> {
    return this.http.post<{ data: { Message: string } }>(`${this.base}/auth/password/forgot`, { Phone: phone }).pipe(map(r => r.data.Message));
  }
  resetPassword(token: string, password: string, confirmation: string): Observable<string> {
    return this.http.post<{ data: { Message: string } }>(`${this.base}/auth/password/reset`,
      { Token: token, Password: password, PasswordConfirmation: confirmation }).pipe(map(r => r.data.Message));
  }
  authMe(): Observable<T.Me> {
    return this.http.get<{ data: T.Me }>(`${this.base}/auth/me`).pipe(map(r => r.data));
  }

  // ---- profile (Phase 7, additive)
  profile(): Observable<T.MemberProfile> {
    return this.http.get<{ data: T.MemberProfile }>(`${this.base}/me`).pipe(map(r => r.data));
  }
  updateProfile(body: T.MemberProfileUpdate): Observable<T.MemberProfile> {
    return this.http.patch<{ data: T.MemberProfile }>(`${this.base}/me`, body, { context: handled() }).pipe(map(r => r.data));
  }
  changePassword(current: string, password: string, confirmation: string): Observable<string> {
    return this.http.post<{ data: { Message: string } }>(`${this.base}/me/password`,
      { CurrentPassword: current, Password: password, PasswordConfirmation: confirmation }, { context: handled() }).pipe(map(r => r.data.Message));
  }

  // ---- board contributions
  boards(q: T.QueryOf<'/api/v1/me/board-contributions', 'get'> = {}): Observable<T.Paged<T.BoardContributionListItem>> {
    return this.http.get<T.Paged<T.BoardContributionListItem>>(`${this.base}/me/board-contributions`, { params: toParams(q) });
  }
  board(uuid: string): Observable<T.BoardContribution> {
    return this.http.get<{ data: T.BoardContribution }>(`${this.base}/board-contributions/${enc(uuid)}`).pipe(map(r => r.data));
  }
  boardStatus(uuid: string): Observable<T.BoardContributionStatus> {
    return this.http.get<{ data: T.BoardContributionStatus }>(`${this.base}/board-contributions/${enc(uuid)}/status`).pipe(map(r => r.data));
  }
  tree(uuid: string, depth: number): Observable<T.TreeNode> {
    return this.http.get<{ data: T.TreeNode }>(`${this.base}/board-contributions/${enc(uuid)}/tree`, { params: toParams({ depth }) })
      .pipe(map(r => r.data));
  }
  history(uuid: string): Observable<T.HistoryEvent[]> {
    return this.http.get<{ data: T.HistoryEvent[] }>(`${this.base}/board-contributions/${enc(uuid)}/history`).pipe(map(r => r.data));
  }
  referrals(uuid: string): Observable<T.ReferralsResponse> {
    return this.http.get<T.ReferralsResponse>(`${this.base}/board-contributions/${enc(uuid)}/referrals`);
  }
  /** POST /board-contributions — Idempotency-Key required; one key per attempt (a retry of the same attempt reuses it). */
  createBoard(body: T.CreateBoardContributionRequest, idempotencyKey: string): Observable<T.BoardContributionCreated> {
    return this.http.post<{ data: T.BoardContributionCreated }>(`${this.base}/board-contributions`, body,
      { headers: { 'Idempotency-Key': idempotencyKey }, context: handled() }).pipe(map(r => r.data));
  }

  // ---- wallet & payouts
  wallet(): Observable<T.Wallet> {
    return this.http.get<{ data: T.Wallet }>(`${this.base}/me/wallet`).pipe(map(r => r.data));
  }
  transactions(q: T.QueryOf<'/api/v1/me/wallet/transactions', 'get'> = {}): Observable<T.Paged<T.WalletTransaction>> {
    return this.http.get<T.Paged<T.WalletTransaction>>(`${this.base}/me/wallet/transactions`, { params: toParams(q) });
  }
  payouts(q: T.QueryOf<'/api/v1/me/payouts', 'get'> = {}): Observable<T.Paged<T.Payout>> {
    return this.http.get<T.Paged<T.Payout>>(`${this.base}/me/payouts`, { params: toParams(q) });
  }

  // ---- notifications
  notifications(q: T.QueryOf<'/api/v1/me/notifications', 'get'> = {}): Observable<T.NotificationsResponse> {
    return this.http.get<T.NotificationsResponse>(`${this.base}/me/notifications`, { params: toParams(q) });
  }
  markRead(id: number): Observable<void> {
    return this.http.post<unknown>(`${this.base}/me/notifications/${id}/read`, {}).pipe(map(() => undefined));
  }
  markAllRead(): Observable<number> {
    return this.http.post<{ data: { Updated: number } }>(`${this.base}/me/notifications/read-all`, {}).pipe(map(r => r.data.Updated));
  }

  // ---- benefits
  benefits(q: T.QueryOf<'/api/v1/me/benefits', 'get'> = {}): Observable<T.Paged<T.BenefitItem>> {
    return this.http.get<T.Paged<T.BenefitItem>>(`${this.base}/me/benefits`, { params: toParams(q) });
  }
  claims(q: T.QueryOf<'/api/v1/me/benefit-claims', 'get'> = {}): Observable<T.Paged<T.BenefitClaim>> {
    return this.http.get<T.Paged<T.BenefitClaim>>(`${this.base}/me/benefit-claims`, { params: toParams(q) });
  }
  claimBenefit(benefitItemId: number, quantity = 1): Observable<T.BenefitClaim> {
    return this.http.post<{ data: T.BenefitClaim }>(`${this.base}/me/benefit-claims`, { BenefitItemId: benefitItemId, Quantity: quantity },
      { context: handled() })
      .pipe(map(r => r.data));
  }
}

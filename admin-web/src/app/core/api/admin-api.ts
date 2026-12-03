import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, map } from 'rxjs';
import { environment } from '../../../environments/environment';
import type * as T from './types';

/** Query object → HttpParams (drops empty values). */
export function toParams(q: object | undefined): HttpParams {
  let p = new HttpParams();
  for (const [k, v] of Object.entries(q ?? {})) {
    if (v !== undefined && v !== null && v !== '') {
      p = p.set(k, String(v));
    }
  }
  return p;
}

/**
 * The ONLY place the admin console talks to the backend. One method per operation in openapi.yaml (api-v1.0);
 * request/response types come from the generated schema. No business rule lives here or anywhere in the UI:
 * the server decides amounts, transitions and permissions, the UI only renders and forwards.
 */
@Injectable({ providedIn: 'root' })
export class AdminApi {
  private readonly http = inject(HttpClient);
  private readonly base = `${environment.apiBaseUrl}/api/v1`;

  // ---- Staff auth
  login(Email: string, Password: string): Observable<T.AdminLoginResult> {
    return this.http.post<{ data: T.AdminLoginResult }>(`${this.base}/admin/auth/login`, { Email, Password }).pipe(map(r => r.data));
  }
  refresh(RefreshToken: string): Observable<T.AdminTokenPair> {
    return this.http.post<{ data: T.AdminTokenPair }>(`${this.base}/admin/auth/refresh`, { RefreshToken }).pipe(map(r => r.data));
  }
  logout(): Observable<void> {
    return this.http.post<void>(`${this.base}/admin/auth/logout`, null);
  }
  changePassword(body: T.ChangePasswordBody): Observable<unknown> {
    return this.http.post(`${this.base}/admin/auth/password`, body);
  }
  me(): Observable<T.AdminMe> {
    return this.http.get<{ data: T.AdminMe }>(`${this.base}/admin/auth/me`).pipe(map(r => r.data));
  }

  // ---- Overview
  dashboard(): Observable<T.Dashboard> {
    return this.http.get<{ data: T.Dashboard }>(`${this.base}/admin/dashboard`).pipe(map(r => r.data));
  }

  // ---- Members
  identities(q: T.IdentityQuery): Observable<T.Paged<T.AdminIdentityListItem>> {
    return this.http.get<T.Paged<T.AdminIdentityListItem>>(`${this.base}/admin/personal-identities`, { params: toParams(q) });
  }
  identity(uuid: string): Observable<T.AdminIdentityDetail> {
    return this.http.get<{ data: T.AdminIdentityDetail }>(`${this.base}/admin/personal-identities/${enc(uuid)}`).pipe(map(r => r.data));
  }
  setKyc(uuid: string, body: T.KycBody): Observable<T.IdentitySummary> {
    return this.http.patch<{ data: T.IdentitySummary }>(`${this.base}/admin/personal-identities/${enc(uuid)}/kyc`, body).pipe(map(r => r.data));
  }
  setAccountStatus(uuid: string, body: T.AccountStatusBody): Observable<T.IdentitySummary> {
    return this.http.patch<{ data: T.IdentitySummary }>(`${this.base}/admin/personal-identities/${enc(uuid)}/status`, body).pipe(map(r => r.data));
  }
  boardContributions(q: T.BcQuery): Observable<T.Paged<T.AdminBcListItem>> {
    return this.http.get<T.Paged<T.AdminBcListItem>>(`${this.base}/admin/board-contributions`, { params: toParams(q) });
  }
  boardContribution(uuid: string): Observable<T.AdminBcDetail> {
    return this.http.get<{ data: T.AdminBcDetail }>(`${this.base}/admin/board-contributions/${enc(uuid)}`).pipe(map(r => r.data));
  }

  // ---- Finance
  payouts(q: T.PayoutQuery): Observable<T.Paged<T.Payout & { MemberName?: string }>> {
    return this.http.get<T.Paged<T.Payout & { MemberName?: string }>>(`${this.base}/admin/payouts`, { params: toParams(q) });
  }
  batchRun(): Observable<T.BatchRunResult> {
    return this.http.post<{ data: T.BatchRunResult }>(`${this.base}/admin/payouts/batch-run`, null).pipe(map(r => r.data));
  }
  markPaid(uuid: string, body: T.MarkPaidBody): Observable<{ payout: T.Payout; replayed: boolean }> {
    return this.http.post<{ data: T.Payout }>(`${this.base}/admin/payouts/${enc(uuid)}/mark-paid`, body, { observe: 'response' })
      .pipe(map(r => ({ payout: r.body!.data, replayed: r.headers.get('Idempotent-Replayed') === 'true' })));
  }

  /** GET /admin/reports/{type}?format=csv (report.finance for payouts). */
  reportCsv(type: 'payouts' | 'contributions' | 'reinsertions' | 'referrals', q: { from?: string; to?: string }): Observable<Blob> {
    return this.http.get(`${this.base}/admin/reports/${type}`, { params: toParams({ ...q, format: 'csv' }), responseType: 'blob' });
  }

  // ---- System
  auditLogs(q: T.AuditQuery): Observable<T.Paged<T.AuditEvent>> {
    return this.http.get<T.Paged<T.AuditEvent>>(`${this.base}/admin/audit-logs`, { params: toParams({ ...q, format: 'json' }) });
  }
  auditLogsCsv(q: T.AuditQuery): Observable<Blob> {
    return this.http.get(`${this.base}/admin/audit-logs`, { params: toParams({ ...q, format: 'csv', page: undefined, per_page: undefined }), responseType: 'blob' });
  }

  // ---- Teams
  staffUsers(q: T.StaffQuery): Observable<T.Paged<T.StaffUser>> {
    return this.http.get<T.Paged<T.StaffUser>>(`${this.base}/admin/staff-users`, { params: toParams(q) });
  }
  staffUser(uuid: string): Observable<T.StaffDetail> {
    return this.http.get<{ data: T.StaffDetail }>(`${this.base}/admin/staff-users/${enc(uuid)}`).pipe(map(r => r.data));
  }
  inviteStaff(body: T.InviteStaffBody): Observable<T.StaffWithTemporaryPassword> {
    return this.http.post<{ data: T.StaffWithTemporaryPassword }>(`${this.base}/admin/staff-users`, body).pipe(map(r => r.data));
  }
  updateStaff(uuid: string, body: T.UpdateStaffBody): Observable<T.StaffUser> {
    return this.http.patch<{ data: T.StaffUser }>(`${this.base}/admin/staff-users/${enc(uuid)}`, body).pipe(map(r => r.data));
  }
  resetStaffPassword(uuid: string): Observable<T.StaffWithTemporaryPassword> {
    return this.http.post<{ data: T.StaffWithTemporaryPassword }>(`${this.base}/admin/staff-users/${enc(uuid)}/reset-password`, null).pipe(map(r => r.data));
  }
}

function enc(uuid: string): string {
  return encodeURIComponent(uuid);
}

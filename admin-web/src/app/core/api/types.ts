/**
 * Aliases over the GENERATED contract types (schema.d.ts ← ../backend/openapi/openapi.yaml, api-v1.0).
 * Never hand-write a DTO here: if a field is missing, the contract is the place to change it (additively).
 * Regenerate with `npm run api:generate`; `npm run api:check` fails when schema.d.ts is stale.
 */
import type { components, paths } from './schema';

type S = components['schemas'];

export type Permission = S['Permission'];
export type AdminRole = S['AdminRole'];
export type KycStatus = S['KycStatus'];
export type AccountStatus = S['AccountStatus'];
export type Level = S['Level'];
export type BcStatus = S['BcStatus'];
export type PageMeta = S['PageMeta'];
export type ApiError = S['Error'];

export type Dashboard = S['Dashboard'];
export type AuditEvent = S['AuditEvent'];
export type AdminIdentityListItem = S['AdminIdentityListItem'];
export type AdminIdentityDetail = S['AdminIdentityDetail'];
export type AdminBcListItem = S['AdminBcListItem'];
export type AdminBcDetail = S['AdminBcDetail'];
export type TreeNode = S['TreeNode'];
export type Payout = S['Payout'];
export type StaffUser = S['StaffUser'];

/** 200 JSON body of an operation, straight from the contract. */
type Json<T> = T extends { content: { 'application/json': infer R } } ? R : never;
export type ResponseOf<P extends keyof paths, M extends keyof paths[P], C extends number = 200> =
  paths[P][M] extends { responses: infer R } ? (C extends keyof R ? Json<R[C]> : never) : never;
export type BodyOf<P extends keyof paths, M extends keyof paths[P]> =
  paths[P][M] extends { requestBody?: { content: { 'application/json': infer B } } } ? B : never;
export type QueryOf<P extends keyof paths, M extends keyof paths[P]> =
  paths[P][M] extends { parameters: { query?: infer Q } } ? NonNullable<Q> : never;

export type AdminLoginResult = ResponseOf<'/api/v1/admin/auth/login', 'post'>['data'];
export type AdminTokenPair = ResponseOf<'/api/v1/admin/auth/refresh', 'post'>['data'];
export type AdminMe = ResponseOf<'/api/v1/admin/auth/me', 'get'>['data'];
export type IdentitySummary = ResponseOf<'/api/v1/admin/personal-identities/{uuid}/kyc', 'patch'>['data'];
export type BatchRunResult = ResponseOf<'/api/v1/admin/payouts/batch-run', 'post'>['data'];
export type StaffWithTemporaryPassword = ResponseOf<'/api/v1/admin/staff-users', 'post', 201>['data'];
export type StaffDetail = ResponseOf<'/api/v1/admin/staff-users/{uuid}', 'get'>['data'];

export type IdentityQuery = QueryOf<'/api/v1/admin/personal-identities', 'get'>;
export type BcQuery = QueryOf<'/api/v1/admin/board-contributions', 'get'>;
export type PayoutQuery = QueryOf<'/api/v1/admin/payouts', 'get'>;
export type AuditQuery = QueryOf<'/api/v1/admin/audit-logs', 'get'>;
export type StaffQuery = QueryOf<'/api/v1/admin/staff-users', 'get'>;

export type KycBody = BodyOf<'/api/v1/admin/personal-identities/{uuid}/kyc', 'patch'>;
export type AccountStatusBody = BodyOf<'/api/v1/admin/personal-identities/{uuid}/status', 'patch'>;
export type MarkPaidBody = BodyOf<'/api/v1/admin/payouts/{uuid}/mark-paid', 'post'>;
export type InviteStaffBody = BodyOf<'/api/v1/admin/staff-users', 'post'>;
export type UpdateStaffBody = BodyOf<'/api/v1/admin/staff-users/{uuid}', 'patch'>;
export type ChangePasswordBody = BodyOf<'/api/v1/admin/auth/password', 'post'>;

export interface Paged<T> { data: T[]; meta: PageMeta }

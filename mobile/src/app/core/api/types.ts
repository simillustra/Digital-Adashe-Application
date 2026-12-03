/**
 * Aliases over the GENERATED contract types (schema.d.ts ← ../backend/openapi/openapi.yaml).
 * Never hand-write a DTO here: a missing field is fixed in the contract (additively), then `npm run api:generate`.
 * `npm run api:check` fails when schema.d.ts is stale. Same approach as admin-web.
 */
import type { components, paths } from './schema';

type S = components['schemas'];

export type KycStatus = S['KycStatus'];
export type AccountStatus = S['AccountStatus'];
export type Level = S['Level'];
export type BoardName = S['BoardName'];
export type BcStatus = S['BcStatus'];
export type ContributionStatus = S['ContributionStatus'];
export type PageMeta = S['PageMeta'];
export type ApiError = S['Error'];

export type Me = S['Me'];
export type MemberProfile = S['MemberProfile'];
export type MemberProfileUpdate = S['MemberProfileUpdate'];
export type BoardContributionListItem = S['BoardContributionListItem'];
export type BoardContribution = S['BoardContribution'];
export type BoardContributionStatus = S['BoardContributionStatus'];
export type BoardContributionCreated = S['BoardContributionCreated'];
export type CreateBoardContributionRequest = S['CreateBoardContributionRequest'];
export type TreeNode = S['MemberTreeNode'];
export type HistoryEvent = S['BcHistoryEvent'];
export type Referral = S['Referral'];
export type Wallet = S['Wallet'];
export type WalletTransaction = S['WalletTransaction'];
export type WalletTransactionType = S['WalletTransactionType'];
export type Payout = S['MemberPayout'];
export type MemberNotification = S['MemberNotification'];
export type BenefitItem = S['MemberBenefitItem'];
export type BenefitClaim = S['MemberBenefitClaim'];
export type BenefitCategory = S['BenefitCategory'];
export type ReinsertionStatus = NonNullable<S['MemberTreeNode']['ReinsertionStatus']>;
export type PayoutStatus = S['MemberPayout']['Status'];
export type ClaimStatus = S['MemberBenefitClaim']['Status'];
export type GovIdType = S['RegisterRequest']['GovIdType'];

/** JSON body of an operation's response, straight from the contract. */
type Json<T> = T extends { content: { 'application/json': infer R } } ? R : never;
export type ResponseOf<P extends keyof paths, M extends keyof paths[P], C extends number = 200> =
  paths[P][M] extends { responses: infer R } ? (C extends keyof R ? Json<R[C]> : never) : never;
export type BodyOf<P extends keyof paths, M extends keyof paths[P]> =
  paths[P][M] extends { requestBody?: { content: { 'application/json': infer B } } } ? B : never;
export type QueryOf<P extends keyof paths, M extends keyof paths[P]> =
  paths[P][M] extends { parameters: { query?: infer Q } } ? NonNullable<Q> : never;

export type RegisterRequest = BodyOf<'/api/v1/auth/register', 'post'>;
export type RegisterResult = ResponseOf<'/api/v1/auth/register', 'post', 201>['data'];
export type LoginResult = ResponseOf<'/api/v1/auth/login', 'post'>['data'];
export type TokenPair = ResponseOf<'/api/v1/auth/refresh', 'post'>['data'];
export type ReferralsResponse = ResponseOf<'/api/v1/board-contributions/{uuid}/referrals', 'get'>;
export type NotificationsResponse = ResponseOf<'/api/v1/me/notifications', 'get'>;
export type Paged<T> = { data: T[]; meta: PageMeta };

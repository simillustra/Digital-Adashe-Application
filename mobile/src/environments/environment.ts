/** Build-time values (angular.json "define"): no secrets, only where the API lives and whether push is wired to a provider. */
declare const API_BASE_URL: string | undefined;
declare const PUSH_ENABLED: boolean | undefined;
declare const PRIVACY_POLICY_URL: string | undefined;

export const environment = {
  /** '' = same origin (dev server proxy, Playwright). Native builds bake in the API origin (README → "Native builds"). */
  apiBaseUrl: typeof API_BASE_URL !== 'undefined' ? API_BASE_URL : '',
  /** Push needs FCM (google-services.json) / APNs set up; until then registration hooks run against a stub (PHASE8_NOTES §4). */
  pushEnabled: typeof PUSH_ENABLED !== 'undefined' ? PUSH_ENABLED : false,
  /** Store listing requirement (Mobile PRD §9.3) — set per build when the policy is published. */
  privacyPolicyUrl: typeof PRIVACY_POLICY_URL !== 'undefined' ? PRIVACY_POLICY_URL : '',
  version: '1.0.0',
};

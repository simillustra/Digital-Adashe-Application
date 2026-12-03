/**
 * Where a notification leads (Web PRD §7.8 "click navigates to related entity when possible").
 * The server's TemplateKey says what it is about; the API does not link a specific record, so this opens the right screen.
 */
export function notificationLink(templateKey: string | null | undefined): string {
  const k = templateKey ?? '';
  if (k.startsWith('payout.')) {
    return '/tabs/wallet';
  }
  if (k.startsWith('bc.') || k.startsWith('board.') || k.startsWith('reinsertion.')) {
    return '/tabs/boards';
  }
  if (k.startsWith('benefit.')) {
    return '/tabs/benefits';
  }
  if (k.startsWith('kyc.') || k.startsWith('auth.')) {
    return '/tabs/profile';
  }
  return '/tabs/profile/notifications';
}

/**
 * Map an opened URL (custom scheme `digitaladashe://…` or an https link to the member site) to an in-app route.
 * Only known screens are accepted; anything else lands on Home. Board UUIDs are validated (no path injection).
 */
const UUID = /^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i;

export function deepLinkRoute(url: string): string {
  let path: string;
  try {
    const u = new URL(url);
    // digitaladashe://boards/<uuid> → host "boards", path "/<uuid>"; https://site/boards/<uuid> → path "/boards/<uuid>"
    path = u.protocol === 'http:' || u.protocol === 'https:' ? u.pathname : `/${u.host}${u.pathname}`;
  } catch {
    return '/tabs/home';
  }
  const parts = path.split('/').filter(Boolean);
  switch (parts[0]) {
    case 'boards':
      return parts[1] && UUID.test(parts[1]) ? `/tabs/boards/${parts[1]}` : '/tabs/boards';
    case 'wallet': case 'payouts': return '/tabs/wallet';
    case 'benefits': return '/tabs/benefits';
    case 'notifications': return '/tabs/profile/notifications';
    case 'profile': return '/tabs/profile';
    default: return '/tabs/home';
  }
}

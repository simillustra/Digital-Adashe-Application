import { deepLinkRoute } from './deep-link';

describe('deepLinkRoute', () => {
  const uuid = '0f3c2b9e-1a2b-4c3d-8e9f-001122334455';
  it('maps the custom scheme and https links to app screens', () => {
    expect(deepLinkRoute(`digitaladashe://boards/${uuid}`)).toBe(`/tabs/boards/${uuid}`);
    expect(deepLinkRoute(`https://adashe.example/boards/${uuid}`)).toBe(`/tabs/boards/${uuid}`);
    expect(deepLinkRoute('digitaladashe://wallet')).toBe('/tabs/wallet');
    expect(deepLinkRoute('digitaladashe://notifications')).toBe('/tabs/profile/notifications');
  });
  it('rejects anything unknown or malformed', () => {
    expect(deepLinkRoute('digitaladashe://boards/..%2Fadmin')).toBe('/tabs/boards');
    expect(deepLinkRoute('digitaladashe://admin/users')).toBe('/tabs/home');
    expect(deepLinkRoute('not a url')).toBe('/tabs/home');
  });
});

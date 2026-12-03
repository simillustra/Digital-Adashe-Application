import type { BoardContributionListItem, TreeNode } from '../api/types';
import { mostActive } from '../../pages/home/home';
import { buildSlots, generations } from './slots';

const node = (uuid: string, extra: Partial<TreeNode> = {}): TreeNode => ({ Uuid: uuid, MemberName: uuid, CurrentLevel: 'L1', BoardName: 'Bronze-1',
  IsYou: false, Children: [], ...extra } as unknown as TreeNode);

describe('tree slots (mobile snap columns)', () => {
  it('one column per generation; open seats under occupied ones; "You" path marked', () => {
    const root = node('me', { IsYou: true, Children: [node('a', { Side: 'LEFT' } as Partial<TreeNode>)] });
    const cols = generations(buildSlots(root, 2));
    expect(cols.length).toBe(3);
    expect(cols[0][0].node?.IsYou).toBeTrue();
    expect(cols[1].map(s => s.node?.Uuid ?? 'open')).toEqual(['a', 'open']);
    expect(cols[2].length).toBe(2);                           // under 'a'; nothing drawn under an open seat
  });
});

describe('Home hero pick', () => {
  const bc = (Uuid: string, Status: string, CurrentLevel: string) => ({ Uuid, Status, CurrentLevel } as BoardContributionListItem);
  it('ACTIVE at the highest level, else the newest; null when none', () => {
    expect(mostActive([bc('a', 'ACTIVE', 'L2'), bc('b', 'ACTIVE', 'L4'), bc('c', 'REINSERTED', 'L9')])?.Uuid).toBe('b');
    expect(mostActive([bc('c', 'REINSERTED', 'L9')])?.Uuid).toBe('c');
    expect(mostActive([])).toBeNull();
  });
});

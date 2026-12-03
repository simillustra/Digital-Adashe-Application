import { TestBed } from '@angular/core/testing';
import type { BoardContributionListItem, TreeNode } from './api/types';
import { toParams } from './api/member-api';
import { safeReturnUrl } from './auth/guards';
import { buildSlots, generations } from './tree/board-tree';
import { LevelBadge } from './ui/level-badge';
import { Motion } from './ui/motion';
import { NairaPipe, humanize, initials } from './ui/pipes';
import { StatusChip } from './ui/status-chip';
import { mostActive } from '../features/dashboard/dashboard';
import { notificationLink } from '../features/notifications/notification-link';
import { tokenFromFragment } from '../features/auth/reset-password';

const node = (uuid: string, you: boolean, children: TreeNode[] = [], side: 'LEFT' | 'RIGHT' | null = null): TreeNode => ({
  Uuid: uuid, ReferralCode: uuid.toUpperCase(), CurrentLevel: 'L1', MemberName: uuid, BoardName: 'Bronze-3', Status: 'ACTIVE',
  ContributionStatus: 'RECEIVED', ReinsertionStatus: 'IN_PROGRESS', TotalPartnersUnder: 0, Side: side, IsYou: you, Children: children,
});

describe('Board tree slots (presentation of the server tree)', () => {
  it('draws two positions under every seat above the last generation; empty ones are "Open"', () => {
    const root = node('root', true, [node('right', false, [], 'RIGHT')]);
    const s = buildSlots(root, 2);
    expect(s.children.map(c => c.node?.Uuid ?? 'open')).toEqual(['open', 'right']);   // position comes from Side, not array order
    expect(s.children[1].children.map(c => c.node)).toEqual([null, null]);
    expect(s.children[0].children).toEqual([]);                                      // an open seat has nothing below it
    expect(generations(s).map(g => g.length)).toEqual([1, 2, 2]);
  });

  it('marks the path from the root down to every other seat of the current user', () => {
    const mine = node('mine', true, [], 'LEFT');
    const root = node('root', true, [node('a', false, [mine], 'LEFT'), node('b', false, [], 'RIGHT')]);
    const s = buildSlots(root, 2);
    expect(s.onPath).toBeTrue();
    expect(s.children[0].onPath).toBeTrue();
    expect(s.children[1].onPath).toBeFalse();
  });

  it('stops at the requested depth', () => {
    const root = node('root', true, [node('a', false, [node('aa', false, [], 'LEFT')], 'LEFT')]);
    expect(generations(buildSlots(root, 1)).length).toBe(2);
  });
});

describe('Display helpers (no business rules)', () => {
  it('the dashboard hero is the ACTIVE board at the highest level, else the newest', () => {
    const b = (uuid: string, level: string, status: string) => ({ Uuid: uuid, CurrentLevel: level, Status: status }) as BoardContributionListItem;
    expect(mostActive([b('new', 'L1', 'ACTIVE'), b('old', 'L5', 'REINSERTED'), b('mid', 'L3', 'ACTIVE')])?.Uuid).toBe('mid');
    expect(mostActive([b('x', 'L9', 'REINSERTED')])?.Uuid).toBe('x');
    expect(mostActive([])).toBeNull();
  });

  it('notifications open the related screen', () => {
    expect(notificationLink('payout.credited')).toBe('/app/payouts');
    expect(notificationLink('board.graduated')).toBe('/app/boards');
    expect(notificationLink('reinsertion.completed')).toBe('/app/boards');
    expect(notificationLink('benefit.claim_update')).toBe('/app/benefits');
    expect(notificationLink('kyc.verified')).toBe('/app/profile');
    expect(notificationLink(null)).toBe('/app/notifications');
  });

  it('reads the reset token from the URL fragment only', () => {
    expect(tokenFromFragment('#token=abc_DEF-123')).toBe('abc_DEF-123');
    expect(tokenFromFragment('token=x&y=1')).toBe('x');
    expect(tokenFromFragment('')).toBe('');
    expect(tokenFromFragment(null)).toBe('');
  });

  it('accepts only in-app return URLs (no open redirect)', () => {
    expect(safeReturnUrl('/app/wallet')).toBe('/app/wallet');
    expect(safeReturnUrl('/app/boards/abc?tab=tree')).toBe('/app/boards/abc?tab=tree');
    for (const bad of ['//evil.com', 'https://evil.com', '/login', 'javascript:alert(1)', '/app\\\\evil', null]) {
      expect(safeReturnUrl(bad)).toBe('/app/dashboard');
    }
  });

  it('formats without computing', () => {
    expect(new NairaPipe().transform(370000)).toBe('₦370,000.00');
    expect(new NairaPipe().transform(1250)).toBe('₦1,250.00');
    expect(humanize('COMPLETED_AND_REINSERTED')).toBe('Completed and reinserted');
    expect(initials('Adaobi Ngozi Okonkwo')).toBe('AO');
    expect(initials('')).toBe('?');
    expect(toParams({ a: 'x', b: '', c: undefined, d: 0 }).keys()).toEqual(['a', 'd']);
  });
});

describe('StatusChip', () => {
  for (const [status, tone] of [['RECEIVED', 'success'], ['IN_PROGRESS', 'info'], ['DUE_FOR_REINSERTION', 'warning'],
    ['COMPLETED_AND_REINSERTED', 'success'], ['PAID', 'success'], ['CALCULATED', 'info'], ['READY', 'warning'], ['FAILED', 'danger'],
    ['PENDING', 'warning'], ['REJECTED', 'danger'], ['SUBMITTED', 'warning']] as const) {
    it(`${status} → ${tone}, text + icon`, () => {
      const f = TestBed.createComponent(StatusChip);
      f.componentRef.setInput('status', status);
      f.detectChanges();
      const el = f.nativeElement.querySelector('.app-chip') as HTMLElement;
      expect(el.classList).toContain(`app-chip-${tone}`);
      expect(el.querySelector('.mdi')).not.toBeNull();
      expect(f.nativeElement.getAttribute('data-status')).toBe(status);
    });
  }
});

describe('LevelBadge', () => {
  for (const [board, tier, icon] of [['Bronze-2', 'Bronze', 'mdi-shield'], ['Silver-1', 'Silver', 'mdi-shield-star'],
    ['Gold-2', 'Gold', 'mdi-shield-crown'], ['Platinum-1', 'Platinum', 'mdi-diamond-stone']] as const) {
    it(`${board} → ${tier} shield with ${icon} (Web PRD §6.1)`, () => {
      const f = TestBed.createComponent(LevelBadge);
      f.componentRef.setInput('level', 'L5');
      f.componentRef.setInput('boardName', board);
      f.componentRef.setInput('labelled', true);
      f.detectChanges();
      const el = f.nativeElement.querySelector('[data-testid="level-badge"]') as HTMLElement;
      expect(el.getAttribute('data-tier')).toBe(tier);
      expect(el.querySelector(`.${icon}`)).not.toBeNull();
      expect(el.getAttribute('role')).toBe('img');
      expect(el.getAttribute('aria-label')).toBe(`${board}, level 5`);
    });
  }
});

describe('Motion gate (Web PRD §4.2)', () => {
  function motion(reduced: boolean): Motion {
    const m = TestBed.inject(Motion);
    m.reduced.set(reduced);
    return m;
  }

  it('reduced motion: never adds an animate.css class, and SweetAlert2 gets no zoomIn', () => {
    const m = motion(true);
    const el = document.createElement('div');
    m.entrance(el, 'fadeInUp', 100);
    expect(m.attention(el, 'pulse')).toBeFalse();
    expect(el.className).toBe('');
    expect(m.swalPopupClass('app-swal')).toBe('app-swal');
  });

  it('motion allowed: entrance classes with a 50 ms-step delay; one attention animation at a time', () => {
    const m = motion(false);
    const el = document.createElement('div');
    m.entrance(el, 'fadeInUp', 100);
    expect(el.classList).toContain('animate__animated');
    expect(el.classList).toContain('animate__fadeInUp');
    expect(el.style.getPropertyValue('--animate-delay')).toBe('100ms');
    expect(m.attention(document.createElement('div'), 'pulse')).toBeTrue();
    expect(m.attention(document.createElement('div'), 'tada')).toBeFalse();
    expect(m.swalPopupClass('app-swal')).toContain('animate__zoomIn');
  });
});

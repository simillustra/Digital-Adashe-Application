import { BreakpointObserver } from '@angular/cdk/layout';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { of } from 'rxjs';
import { BoardTree } from './board-tree';

const TREE = {
  Uuid: 'r', ReferralCode: 'ROOT1', CurrentLevel: 'L2', MemberName: 'Ada Okafor', BoardName: 'Bronze-2', Status: 'ACTIVE', ContributionStatus: 'RECEIVED',
  ReinsertionStatus: 'IN_PROGRESS', TotalPartnersUnder: 3, Side: null, IsYou: true, Children: [
    { Uuid: 'a', ReferralCode: 'A1', CurrentLevel: 'L1', MemberName: 'Chinedu Okeke', BoardName: 'Bronze-3', Status: 'ACTIVE', ContributionStatus: 'RECEIVED',
      ReinsertionStatus: 'IN_PROGRESS', TotalPartnersUnder: 1, Side: 'LEFT', IsYou: false, Children: [] },
  ],
};

describe('<app-board-tree>', () => {
  function render(mobile: boolean): HTMLElement {
    TestBed.configureTestingModule({
      imports: [BoardTree],
      providers: [provideRouter([]), provideHttpClient(), provideHttpClientTesting(),
        { provide: BreakpointObserver, useValue: { observe: () => of({ matches: mobile, breakpoints: {} }) } }],
    });
    const f = TestBed.createComponent(BoardTree);
    f.componentRef.setInput('rootBcUuid', 'r');
    f.detectChanges();
    const req = TestBed.inject(HttpTestingController).expectOne('/api/v1/board-contributions/r/tree?depth=2');
    req.flush({ data: TREE });
    f.detectChanges();
    return Object.assign(f.nativeElement as HTMLElement, { fixture: f });
  }

  it('desktop: vertical tree; the current user\'s seat has the "You" label; open seats are drawn', () => {
    const el = render(false);
    expect(el.querySelector('.app-vtree')).not.toBeNull();
    expect(el.querySelectorAll('[data-testid="seat-you"]').length).toBe(1);
    expect(el.querySelector('[data-testid="seat-you"]')!.textContent).toContain('You');
    expect(el.querySelectorAll('[data-testid="seat"]').length).toBe(1);
    expect(el.querySelectorAll('[data-testid="seat-open"]').length).toBe(3);   // right of the root + 2 under Chinedu
  });

  it('mobile: one snap column per generation', () => {
    const el = render(true);
    expect(el.querySelector('[data-testid="tree-scroller"]')).not.toBeNull();
    expect(Array.from(el.querySelectorAll('.app-tree-col')).map(c => c.querySelectorAll('.app-seat').length)).toEqual([1, 2, 2]);
  });

  it('selecting a seat opens the sheet with the server statuses; only your own seat links to its detail', () => {
    const el = render(true) as HTMLElement & { fixture: { detectChanges(): void } };
    (el.querySelector('[data-testid="seat"]') as HTMLButtonElement).click();
    el.fixture.detectChanges();
    const sheet = el.querySelector('[data-testid="seat-sheet"]')!;
    expect(sheet.getAttribute('data-mode')).toBe('bottom');
    expect(sheet.textContent).toContain('Chinedu Okeke');
    expect(Array.from(sheet.querySelectorAll('app-status-chip')).map(c => c.getAttribute('data-status'))).toEqual(['RECEIVED', 'IN_PROGRESS']);
    expect(sheet.querySelector('[data-testid="sheet-open"]')).toBeNull();
    (el.querySelector('[data-testid="seat-you"]') as HTMLButtonElement).click();
    el.fixture.detectChanges();
    expect(el.querySelector('[data-testid="sheet-open"]')).not.toBeNull();
  });
});

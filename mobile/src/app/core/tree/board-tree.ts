import { ChangeDetectionStrategy, Component, ElementRef, computed, effect, inject, input, signal, untracked } from '@angular/core';
import { Router } from '@angular/router';
import { IonContent, IonLabel, IonModal, IonSegment, IonSegmentButton } from '@ionic/angular/standalone';
import { MemberApi } from '../api/member-api';
import type { TreeNode } from '../api/types';
import { Feedback } from '../native/feedback.service';
import { LevelBadge } from '../ui/level-badge';
import { reducedMotion } from '../ui/motion';
import { Resource } from '../ui/resource';
import { ErrorState, Skeleton } from '../ui/states';
import { StatusChip } from '../ui/status-chip';
import { SeatCard } from './seat-card';
import { buildSlots, generations } from './slots';

/**
 * The board tree on mobile (Mobile PRD §5.4, §8):
 *  - generations left → right, `scroll-snap-type: x mandatory`, one snap point per generation;
 *  - the current user's seat (IsYou from the API) is centred on open, with a gold ring and a "You" label;
 *  - seats ≥ 72 px; open seats as a dashed ring with mdi-account-plus; light, non-interactive connectors;
 *  - tap a seat → bottom sheet (ion-modal with breakpoints) with status chips and "Open full detail" (own seats only:
 *    another member's BC detail is not visible to you — the API answers 404);
 *  - depth 1–4 (segment), refetching GET …/tree?depth=n.
 */
@Component({
  selector: 'app-board-tree',
  imports: [SeatCard, StatusChip, LevelBadge, Skeleton, ErrorState, IonModal, IonContent, IonSegment, IonSegmentButton, IonLabel],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="app-tree" data-testid="board-tree">
    <div class="app-tree-depth">
      <span id="depth-label">Generations</span>
      <ion-segment [value]="depth()" (ionChange)="setDepth($event.detail.value)" aria-labelledby="depth-label" data-testid="depth">
        @for (d of depths; track d) { <ion-segment-button [value]="d" [attr.data-testid]="'depth-' + d"><ion-label>{{ d }}</ion-label></ion-segment-button> }
      </ion-segment>
    </div>
    @if (tree.loading()) { <app-skeleton [rows]="2" [height]="120" /> }
    @else if (tree.error()) { <app-error-state [failure]="tree.error()" (retry)="tree.load()" /> }
    @else {
      <div class="app-tree-scroller" tabindex="0" role="region" aria-label="Board tree — swipe sideways for each generation" data-testid="tree-scroller">
        @for (col of columns(); track $index; let gi = $index; let last = $last) {
          <div class="app-tree-col" [attr.data-gen]="gi">
            <div class="app-tree-col-title">{{ gi === 0 ? 'Board' : 'Generation ' + gi }}</div>
            <div class="app-tree-col-seats">
              @for (s of col; track s.key) {
                <app-seat-card [node]="s.node" [selected]="selected()?.Uuid === s.node?.Uuid" (pick)="pick($event)" [class.app-seat-path]="s.onPath" />
              }
            </div>
          </div>
          @if (!last) { <div class="app-tree-link" aria-hidden="true"></div> }
        }
      </div>
    }
  </div>

  <ion-modal [isOpen]="selected() !== null" [initialBreakpoint]="0.55" [breakpoints]="[0, 0.55, 0.9]" [handle]="true"
    (didDismiss)="selected.set(null)" aria-label="Seat details" class="app-seat-modal">
    <ng-template>
      <ion-content class="ion-padding" data-testid="seat-sheet">
        @if (selected(); as n) {
          <div class="app-sheet-head">
            <app-level-badge [level]="n.CurrentLevel" [boardName]="n.BoardName" size="md" [labelled]="true" />
            <div class="app-min0">
              <h2 class="app-sheet-name" data-testid="sheet-name">{{ n.MemberName }}@if (n.IsYou) { <span class="app-you-pill">You</span> }</h2>
              <div class="app-muted">{{ n.BoardName }} · {{ n.CurrentLevel }}</div>
            </div>
          </div>
          <div class="app-chips"><app-status-chip [status]="n.ContributionStatus" label="Contribution" /><app-status-chip [status]="n.ReinsertionStatus" label="Reinsertion" /></div>
          <dl class="app-dl"><dt>Partners under</dt><dd data-testid="sheet-partners">{{ n.TotalPartnersUnder }}</dd><dt>Referral code</dt><dd class="app-mono">{{ n.ReferralCode }}</dd></dl>
          @if (n.IsYou) {
            <button type="button" class="app-btn app-btn-primary app-btn-block" (click)="open(n)" data-testid="sheet-open">Open full detail</button>
          } @else {
            <p class="app-muted app-small"><i class="mdi mdi-lock-outline" aria-hidden="true"></i> This seat belongs to another member — only its summary is shown.</p>
          }
          <button type="button" class="app-btn app-btn-outline app-btn-block" (click)="selected.set(null)">Close</button>
        }
      </ion-content>
    </ng-template>
  </ion-modal>`,
})
export class BoardTree {
  private readonly api = inject(MemberApi);
  private readonly host = inject(ElementRef<HTMLElement>);
  private readonly router = inject(Router);
  private readonly feedback = inject(Feedback);
  readonly rootBcUuid = input.required<string>();
  readonly depths = [1, 2, 3, 4];
  readonly depth = signal(2);
  readonly selected = signal<TreeNode | null>(null);
  readonly tree = new Resource<TreeNode>(() => this.api.tree(this.rootBcUuid(), this.depth()));
  readonly columns = computed(() => { const t = this.tree.data(); return t ? generations(buildSlots(t, this.depth())) : []; });

  constructor() {
    effect(() => {
      this.rootBcUuid();
      untracked(() => this.tree.load());
    });
    effect(() => {
      if (this.tree.data()) {
        untracked(() => setTimeout(() => this.centreYou(), 0));
      }
    });
  }

  setDepth(v: unknown): void {
    const d = Number(v);
    if (d >= 1 && d <= 4 && d !== this.depth()) {
      this.depth.set(d);
      this.feedback.selection();
      this.tree.load();
    }
  }

  pick(n: TreeNode): void {
    this.feedback.selection();
    this.selected.set(n);
  }

  open(n: TreeNode): void {
    this.selected.set(null);
    void this.router.navigateByUrl(`/tabs/boards/${n.Uuid}`);
  }

  /** Centre the current user's seat in the scroller (horizontally) on open. */
  private centreYou(): void {
    const host = this.host.nativeElement as HTMLElement;
    const you = host.querySelector('[data-testid="seat-you"]') as HTMLElement | null;
    const sc = host.querySelector('.app-tree-scroller') as HTMLElement | null;
    if (!you || !sc) {
      return;
    }
    const col = you.closest('.app-tree-col') as HTMLElement;
    sc.scrollTo({ left: col.offsetLeft - (sc.clientWidth - col.clientWidth) / 2, behavior: reducedMotion() ? 'auto' : 'smooth' });
    const colSeats = col.querySelector('.app-tree-col-seats') as HTMLElement;
    colSeats.scrollTop = you.offsetTop - (colSeats.clientHeight - you.clientHeight) / 2;
  }
}

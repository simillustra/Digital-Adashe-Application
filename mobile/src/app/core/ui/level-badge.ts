import { ChangeDetectionStrategy, Component, computed, input } from '@angular/core';

type Tier = 'Bronze' | 'Silver' | 'Gold' | 'Platinum';

/** Web PRD §6.1 visual direction per tier. The tier is read from the server's BoardName (e.g. "Silver-1"). */
const TIERS: Record<Tier, { from: string; to: string; edge: string; icon: string; ink: string }> = {
  Bronze: { from: '#E3A86B', to: '#9C5B26', edge: '#7A4519', icon: 'mdi-shield', ink: '#3B200A' },
  Silver: { from: '#F1F4F7', to: '#9AA6B2', edge: '#6E7A86', icon: 'mdi-shield-star', ink: '#26303A' },
  Gold: { from: '#F6DE84', to: '#C9A227', edge: '#8F7212', icon: 'mdi-shield-crown', ink: '#3A2E05' },
  Platinum: { from: '#F3F8FC', to: '#A9C1D3', edge: '#6F8EA6', icon: 'mdi-diamond-stone', ink: '#1F3445' },
};

/**
 * `<app-level-badge>` (Web PRD §8): an inline SVG shield per tier with the mdi overlay icon and the level code.
 * SVG (not a heavy PNG) per Responsive addendum §6. Decorative unless `labelled` (then it carries an accessible name).
 */
@Component({
  selector: 'app-level-badge',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<span class="app-badge" [class]="'app-badge app-badge-' + size() + ' app-badge-' + tier().toLowerCase()"
      [attr.role]="labelled() ? 'img' : null" [attr.aria-label]="labelled() ? ariaLabel() : null" [attr.aria-hidden]="labelled() ? null : 'true'"
      data-testid="level-badge" [attr.data-tier]="tier()">
    <svg viewBox="0 0 64 72" focusable="false" aria-hidden="true">
      <defs>
        <linearGradient [attr.id]="gid()" x1="0" y1="0" x2="0.9" y2="1">
          <stop offset="0" [attr.stop-color]="t().from" /><stop offset="1" [attr.stop-color]="t().to" />
        </linearGradient>
      </defs>
      <path d="M32 3 L58 12 V34 C58 51 46 63 32 69 C18 63 6 51 6 34 V12 Z" [attr.fill]="'url(#' + gid() + ')'" [attr.stroke]="t().edge" stroke-width="2.5" />
      <path d="M32 9 L52 16 V34 C52 47 43 57 32 62" fill="none" stroke="#fff" stroke-opacity=".45" stroke-width="2" />
    </svg>
    <i class="mdi app-badge-icon" [class]="'mdi app-badge-icon ' + t().icon" [style.color]="t().ink" aria-hidden="true"></i>
    <span class="app-badge-level" [style.color]="t().ink">{{ level() }}</span>
  </span>`,
})
export class LevelBadge {
  private static seq = 0;
  readonly level = input.required<string>();
  readonly boardName = input.required<string | null | undefined>();
  readonly size = input<'sm' | 'md' | 'lg'>('md');
  readonly labelled = input(false);
  private readonly id = ++LevelBadge.seq;
  readonly gid = computed(() => `app-badge-g${this.id}`);
  readonly tier = computed<Tier>(() => {
    const t = (this.boardName() ?? '').split('-')[0] as Tier;
    return TIERS[t] ? t : 'Bronze';
  });
  readonly t = computed(() => TIERS[this.tier()]);
  readonly ariaLabel = computed(() => `${this.boardName() ?? this.tier()}, level ${this.level().replace('L', '')}`);
}

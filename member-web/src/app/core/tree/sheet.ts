import { A11yModule } from '@angular/cdk/a11y';
import { ChangeDetectionStrategy, Component, ElementRef, HostListener, effect, inject, input, output, viewChild } from '@angular/core';
import { Motion } from '../ui/motion';

/**
 * Bottom sheet on mobile, side panel on desktop (Responsive addendum §3.3, §5.3): focus trapped while open, Esc / backdrop /
 * close button dismiss it, focus returns to the seat that opened it. Enters with animate__slideInUp (mobile) when motion is allowed.
 */
@Component({
  selector: 'app-sheet',
  imports: [A11yModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `@if (open()) {
    <div class="app-sheet-backdrop" (click)="closed.emit()" aria-hidden="true"></div>
    <section #panel class="app-sheet" [class.app-sheet-bottom]="mode() === 'bottom'" [class.app-sheet-side]="mode() === 'side'"
        role="dialog" aria-modal="true" [attr.aria-label]="label()" cdkTrapFocus [cdkTrapFocusAutoCapture]="true" data-testid="seat-sheet"
        [attr.data-mode]="mode()">
      @if (mode() === 'bottom') { <span class="app-sheet-grip" aria-hidden="true"></span> }
      <button type="button" class="btn btn-light btn-touch app-sheet-close" (click)="closed.emit()" aria-label="Close"><i class="mdi mdi-close fs-5" aria-hidden="true"></i></button>
      <ng-content />
    </section>
  }`,
})
export class Sheet {
  readonly open = input(false);
  readonly mode = input<'bottom' | 'side'>('bottom');
  readonly label = input('Details');
  readonly closed = output<void>();
  private readonly panel = viewChild<ElementRef<HTMLElement>>('panel');
  private readonly motion = inject(Motion);

  constructor() {
    effect(() => {
      const el = this.panel()?.nativeElement;
      if (el) {
        this.motion.entrance(el, this.mode() === 'bottom' ? 'slideInUp' : 'fadeIn');
      }
    });
  }

  @HostListener('document:keydown.escape')
  onEsc(): void {
    if (this.open()) {
      this.closed.emit();
    }
  }
}

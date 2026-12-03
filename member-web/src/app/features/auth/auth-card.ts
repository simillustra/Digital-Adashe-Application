import { ChangeDetectionStrategy, Component, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Animate } from '../../core/ui/motion';

/** Centred card on a soft green background, max-width 420 px; edge-to-edge with 1 rem padding on very small screens. */
@Component({
  selector: 'app-auth-card',
  imports: [RouterLink, Animate],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="app-auth">
    <div class="app-auth-card" appAnimate="fadeIn">
      <a routerLink="/" class="app-brand mb-3" aria-label="Digital Adashe home">
        <span class="app-brand-mark" aria-hidden="true"><i class="mdi mdi-account-group"></i></span><span class="app-brand-word">Digital Adashe</span>
      </a>
      <h1 class="h4 fw-bold mb-1">{{ title() }}</h1>
      @if (subtitle()) { <p class="text-muted mb-4">{{ subtitle() }}</p> }
      <ng-content />
    </div>
  </div>`,
})
export class AuthCard {
  readonly title = input.required<string>();
  readonly subtitle = input('');
}

import { ChangeDetectionStrategy, Component } from '@angular/core';
import { RouterLink } from '@angular/router';
import { EmptyState } from '../../core/ui/states';

@Component({
  selector: 'app-not-found',
  imports: [RouterLink, EmptyState],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<section class="app-page"><app-empty-state icon="mdi-map-marker-question-outline" title="Page not found" message="The page you are looking for does not exist.">
    <a routerLink="/app/dashboard" class="btn btn-brand btn-touch">Go to my dashboard</a></app-empty-state></section>`,
})
export class NotFound {}

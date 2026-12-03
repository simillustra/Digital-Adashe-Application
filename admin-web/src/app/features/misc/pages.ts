import { ChangeDetectionStrategy, Component, inject } from '@angular/core';
import { RouterLink } from '@angular/router';
import { AuthService } from '../../core/auth/auth.service';
import { homeRoute } from '../../core/nav';

/** Interaction States §7.5 — full-page "You don't have permission" with a link home. */
@Component({
  selector: 'da-forbidden',
  imports: [RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="da-empty" data-testid="forbidden">
    <i class="mdi mdi-lock-outline" aria-hidden="true"></i>
    <h1 class="h4 da-empty-title">You don’t have permission to open this page</h1>
    <p class="da-empty-text">Your role ({{ auth.me()?.Role }}) does not include this module. Ask a Super Admin if you need access.</p>
    <a class="btn btn-admin-primary btn-touch" [routerLink]="home()">Go to my home page</a>
  </div>`,
})
export class Forbidden {
  protected readonly auth = inject(AuthService);
  home(): string { return homeRoute(p => this.auth.can(p)); }
}

@Component({
  selector: 'da-not-found',
  imports: [RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="da-empty"><i class="mdi mdi-map-marker-question-outline" aria-hidden="true"></i>
    <h1 class="h4 da-empty-title">Page not found</h1><a class="btn btn-admin-primary btn-touch" routerLink="/">Go home</a></div>`,
})
export class NotFound {}

/** Landing page for roles whose modules are not part of the Phase 6 console yet (e.g. RISK_MANAGER, MEMBER_WELFARE). */
@Component({
  selector: 'da-welcome',
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<div class="da-empty" data-testid="welcome">
    <i class="mdi mdi-hand-wave-outline" aria-hidden="true"></i>
    <h1 class="h4 da-empty-title">Welcome, {{ auth.me()?.FullName }}</h1>
    <p class="da-empty-text">You are signed in as <strong>{{ auth.me()?.Role }}</strong>. The screens for your role are not in this release of the console yet;
      the API already supports them.</p>
  </div>`,
})
export class Welcome {
  protected readonly auth = inject(AuthService);
}

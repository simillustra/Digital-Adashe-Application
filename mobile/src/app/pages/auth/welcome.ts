import { ChangeDetectionStrategy, Component, ElementRef, inject, signal, viewChild } from '@angular/core';
import { Router } from '@angular/router';
import { IonContent } from '@ionic/angular/standalone';
import { PREFERENCES } from '../../core/native/plugins';

/** First-run welcome (Mobile PRD §4.7): 3 screens max — Contribute → Progress → Payout / Reinsert — Skip always available. */
@Component({
  selector: 'app-welcome',
  imports: [IonContent],
  changeDetection: ChangeDetectionStrategy.OnPush,
  template: `<ion-content class="app-auth-bg">
    <div class="app-welcome">
      <button type="button" class="app-skip-btn" (click)="finish()" data-testid="welcome-skip">Skip</button>
      <div #track class="app-welcome-track" (scroll)="onScroll()" data-testid="welcome-track">
        @for (s of slides; track s.title) {
          <section class="app-welcome-slide" [attr.aria-label]="s.title">
            <span class="app-welcome-art" aria-hidden="true"><i class="mdi" [class]="'mdi ' + s.icon"></i></span>
            <h1>{{ s.title }}</h1><p>{{ s.text }}</p>
          </section>
        }
      </div>
      <div class="app-dots" aria-hidden="true">@for (s of slides; track s.title; let i = $index) { <span [class.on]="i === index()"></span> }</div>
      <button type="button" class="app-btn app-btn-gold app-btn-block" (click)="next()" data-testid="welcome-next">{{ index() < slides.length - 1 ? 'Next' : 'Get started' }}</button>
    </div>
  </ion-content>`,
})
export class Welcome {
  private readonly router = inject(Router);
  private readonly prefs = inject(PREFERENCES);
  private readonly track = viewChild.required<ElementRef<HTMLElement>>('track');
  readonly index = signal(0);
  readonly slides = [
    { icon: 'mdi-hand-coin-outline', title: 'Contribute', text: 'Take your seat on a board with one contribution and a verified identity.' },
    { icon: 'mdi-stairs-up', title: 'Progress', text: 'Rise through the levels as partners join beneath you — watch it live in your tree.' },
    { icon: 'mdi-cash-multiple', title: 'Payout & reinsert', text: 'Each level pays into your wallet; at the top you start a new cycle automatically.' },
  ];

  onScroll(): void {
    const el = this.track().nativeElement;
    this.index.set(Math.round(el.scrollLeft / el.clientWidth));
  }

  next(): void {
    if (this.index() >= this.slides.length - 1) {
      void this.finish();
      return;
    }
    const el = this.track().nativeElement;
    el.scrollTo({ left: (this.index() + 1) * el.clientWidth, behavior: 'smooth' });
    this.index.update(i => i + 1);
  }

  async finish(): Promise<void> {
    await this.prefs.set({ key: 'welcomeSeen', value: '1' });
    await this.router.navigateByUrl('/login', { replaceUrl: true });
  }
}

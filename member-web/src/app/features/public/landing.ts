import { AfterViewInit, ChangeDetectionStrategy, Component, DestroyRef, ElementRef, inject } from '@angular/core';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { AuthService } from '../../core/auth/auth.service';
import { Motion } from '../../core/ui/motion';

/**
 * Public landing (Web PRD §7.1): hero with Join / Login, 4-step "how it works" strip, trust bar, footer.
 * Sections fade in on scroll (IntersectionObserver) unless reduced motion is on. /about and /how-it-works scroll here.
 */
@Component({
  selector: 'app-landing',
  imports: [RouterLink],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './landing.html',
})
export class Landing implements AfterViewInit {
  readonly auth = inject(AuthService);
  private readonly host = inject(ElementRef<HTMLElement>);
  private readonly motion = inject(Motion);
  private readonly route = inject(ActivatedRoute);
  private readonly destroyRef = inject(DestroyRef);
  readonly steps = [
    { icon: 'mdi-hand-coin-outline', title: 'Contribute', text: 'Join a board with one contribution and your verified identity.' },
    { icon: 'mdi-stairs-up', title: 'Progress', text: 'Rise through nine levels as partners join beneath you.' },
    { icon: 'mdi-cash-multiple', title: 'Payout', text: 'Each level you reach is paid into your wallet.' },
    { icon: 'mdi-sync', title: 'Reinsert', text: 'At the top you start a new cycle automatically.' },
  ];
  readonly year = new Date().getFullYear();

  ngAfterViewInit(): void {
    const anchor = this.route.snapshot.data['anchor'] as string | undefined;
    if (anchor) {
      this.host.nativeElement.querySelector(`#${anchor}`)?.scrollIntoView({ block: 'start' });
    }
    if (typeof IntersectionObserver === 'undefined' || !this.motion.allowed) {
      return;
    }
    const io = new IntersectionObserver(entries => {
      for (const e of entries) {
        if (e.isIntersecting) {
          this.motion.entrance(e.target as HTMLElement, 'fadeIn');
          io.unobserve(e.target);
        }
      }
    }, { threshold: 0.15 });
    this.host.nativeElement.querySelectorAll('[data-reveal]').forEach((el: Element) => io.observe(el));
    this.destroyRef.onDestroy(() => io.disconnect());
  }
}

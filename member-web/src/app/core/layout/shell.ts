import { ChangeDetectionStrategy, Component, ElementRef, HostListener, computed, effect, inject, signal, untracked, viewChild } from '@angular/core';
import { toSignal } from '@angular/core/rxjs-interop';
import { ActivatedRoute, NavigationEnd, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { filter, map } from 'rxjs';
import { AuthService } from '../auth/auth.service';
import { NAV } from '../nav';
import { Motion } from '../ui/motion';
import { NairaPipe, initials } from '../ui/pipes';
import { SwalService } from '../ui/swal.service';
import { UnreadService } from './unread.service';

/**
 * `<app-shell>` (Web PRD §3, §8; Responsive addendum §2):
 *  - top bar: logo + wordmark, page title, notification bell (badge), wallet balance chip (≥ 992), avatar menu (Profile / Logout);
 *  - ≥ 992 px: fixed left sidebar, active item = solid green left border + bold label;
 *  - < 992 px: fixed bottom tab bar (7 items, icon + short label, filled icon when active) above the safe-area inset.
 */
@Component({
  selector: 'app-shell',
  imports: [RouterOutlet, RouterLink, RouterLinkActive, NairaPipe],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './shell.html',
})
export class Shell {
  readonly auth = inject(AuthService);
  readonly unread = inject(UnreadService);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly swal = inject(SwalService);
  private readonly motion = inject(Motion);
  readonly nav = NAV;
  readonly menuOpen = signal(false);
  readonly initials = computed(() => initials(this.auth.me()?.FullName));
  private readonly bell = viewChild<ElementRef<HTMLElement>>('bellBadge');
  private readonly menuButton = viewChild<ElementRef<HTMLButtonElement>>('menuButton');
  private lastUnread = -1;

  /** Page title from the deepest route's data.title. */
  readonly title = toSignal(this.router.events.pipe(filter(e => e instanceof NavigationEnd), map(() => this.deepestTitle())), { initialValue: this.deepestTitle() });

  constructor() {
    this.router.events.pipe(filter(e => e instanceof NavigationEnd)).subscribe(() => {
      this.menuOpen.set(false);
      void this.unread.refresh();
    });
    void this.unread.refresh();
    // A new notification → bounce the bell badge once (Web PRD §4.1 "New notification: animate__bounceIn").
    effect(() => {
      const n = this.unread.count();
      untracked(() => {
        const el = this.bell()?.nativeElement;
        if (el && this.lastUnread >= 0 && n > this.lastUnread) {
          this.motion.attention(el, 'bounceIn');
        }
        this.lastUnread = n;
      });
    });
  }

  toggleMenu(): void {
    this.menuOpen.update(v => !v);
  }

  async logout(): Promise<void> {
    this.menuOpen.set(false);
    const ok = await this.swal.confirm({ title: 'Sign out?', text: 'You will need your phone number and password to sign in again.',
      confirmText: 'Sign out', icon: 'question', action: async () => true });
    if (ok) {
      await this.auth.logout();
    }
  }

  @HostListener('document:keydown.escape')
  closeMenu(): void {
    if (this.menuOpen()) {
      this.menuOpen.set(false);
      this.menuButton()?.nativeElement.focus();
    }
  }

  @HostListener('document:click', ['$event'])
  outside(e: MouseEvent): void {
    if (this.menuOpen() && !(e.target as HTMLElement).closest('.app-avatar-menu')) {
      this.menuOpen.set(false);
    }
  }

  private deepestTitle(): string {
    let r = this.route.snapshot;
    while (r.firstChild) {
      r = r.firstChild;
    }
    return (r.data['title'] as string) ?? '';
  }
}

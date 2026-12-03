import { A11yModule } from '@angular/cdk/a11y';
import { ChangeDetectionStrategy, Component, ElementRef, HostListener, computed, inject, signal, viewChild } from '@angular/core';
import { NavigationEnd, Router, RouterLink, RouterLinkActive, RouterOutlet } from '@angular/router';
import { filter } from 'rxjs';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { AuthService } from '../auth/auth.service';
import { visibleNav } from '../nav';

/**
 * Admin layout (Admin Web PRD §3, §12):
 *   ≥ 992 px  fixed left sidebar, top bar with page title, admin name + role badge;
 *   < 992 px  sidebar becomes an off-canvas drawer (hamburger), dimmed overlay, focus trapped while open,
 *             Esc / overlay / link closes it and focus returns to the hamburger.
 * Menu items the role lacks are never rendered.
 */
@Component({
  selector: 'da-shell',
  imports: [RouterOutlet, RouterLink, RouterLinkActive, A11yModule],
  changeDetection: ChangeDetectionStrategy.OnPush,
  templateUrl: './shell.html',
})
export class Shell {
  protected readonly auth = inject(AuthService);
  private readonly router = inject(Router);
  protected readonly nav = computed(() => visibleNav(p => this.auth.can(p)));
  protected readonly open = signal(false);
  private readonly hamburger = viewChild<ElementRef<HTMLButtonElement>>('hamburger');

  constructor() {
    this.router.events.pipe(filter(e => e instanceof NavigationEnd), takeUntilDestroyed()).subscribe(() => this.close(false));
  }

  toggle(): void {
    this.open.update(v => !v);
  }

  close(returnFocus = true): void {
    if (!this.open()) {
      return;
    }
    this.open.set(false);
    if (returnFocus) {
      this.hamburger()?.nativeElement.focus();
    }
  }

  @HostListener('document:keydown.escape')
  onEscape(): void {
    this.close();
  }

  logout(): void {
    void this.auth.logout();
  }
}

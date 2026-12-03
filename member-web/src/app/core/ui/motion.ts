import { DestroyRef, Directive, ElementRef, Injectable, effect, inject, input, signal } from '@angular/core';

export type Entrance = 'fadeIn' | 'fadeInUp' | 'slideInUp' | 'zoomIn';
export type Attention = 'pulse' | 'tada' | 'heartBeat' | 'bounceIn' | 'headShake';

/**
 * animate.css gate (Web PRD §4.2, Responsive addendum §6.1):
 *  - `prefers-reduced-motion: reduce` → no animate.css class is ever added (and styles.scss also neutralises them);
 *  - at most ONE attention animation runs at a time;
 *  - animations run on route enter / data change only (the directive animates once, when its element is created).
 */
@Injectable({ providedIn: 'root' })
export class Motion {
  private readonly query = typeof matchMedia === 'function' ? matchMedia('(prefers-reduced-motion: reduce)') : null;
  readonly reduced = signal(this.query?.matches ?? false);
  private attentionBusy = false;

  constructor() {
    this.query?.addEventListener?.('change', e => this.reduced.set(e.matches));
  }

  get allowed(): boolean {
    return !this.reduced();
  }

  /** Classes for a SweetAlert2 popup (Web PRD §5.1: animate__zoomIn), or none under reduced motion. */
  swalPopupClass(extra = ''): string {
    return [extra, this.allowed ? 'animate__animated animate__zoomIn animate__faster' : ''].filter(Boolean).join(' ');
  }

  entrance(el: HTMLElement, name: Entrance, delayMs = 0): void {
    if (!this.allowed) {
      return;
    }
    if (delayMs > 0) {
      el.style.setProperty('--animate-delay', `${delayMs}ms`);
      el.classList.add('animate__delay-1s');   // animate.css reads --animate-delay for this class
    }
    el.classList.add('animate__animated', `animate__${name}`);
    el.addEventListener('animationend', () => {
      el.classList.remove('animate__animated', `animate__${name}`, 'animate__delay-1s');
      el.style.removeProperty('--animate-delay');
    }, { once: true });
  }

  /** One attention animation at a time (Web PRD §4.2); returns false when skipped. */
  attention(el: HTMLElement, name: Attention): boolean {
    if (!this.allowed || this.attentionBusy) {
      return false;
    }
    this.attentionBusy = true;
    el.classList.add('animate__animated', `animate__${name}`);
    const done = () => {
      el.classList.remove('animate__animated', `animate__${name}`);
      this.attentionBusy = false;
    };
    el.addEventListener('animationend', done, { once: true });
    setTimeout(() => this.attentionBusy && done(), 2000);   // safety net (element removed mid-animation)
    return true;
  }
}

/**
 * `<div appAnimate="fadeInUp" [animateIndex]="i">` — entrance animation when the element appears,
 * staggered 50 ms per index (Web PRD §4.1 "Card appear (stagger) 50 ms per card").
 */
@Directive({ selector: '[appAnimate]' })
export class Animate {
  readonly appAnimate = input<Entrance | ''>('fadeIn');
  readonly animateIndex = input(0);
  private readonly el = inject(ElementRef<HTMLElement>);
  private readonly motion = inject(Motion);
  private done = false;

  constructor() {
    effect(() => {
      const name = this.appAnimate();
      if (!this.done && name) {
        this.done = true;
        this.motion.entrance(this.el.nativeElement, name, Math.min(this.animateIndex(), 12) * 50);
      }
    });
    inject(DestroyRef);
  }
}

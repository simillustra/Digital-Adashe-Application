/** Mobile PRD §2.4: respect the system "reduce motion" setting (Ionic page transitions are turned off too — app.config). */
export function reducedMotion(): boolean {
  return typeof matchMedia === 'function' && matchMedia('(prefers-reduced-motion: reduce)').matches;
}

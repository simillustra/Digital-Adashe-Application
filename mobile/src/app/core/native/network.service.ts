import { Injectable, NgZone, inject, signal } from '@angular/core';
import { NETWORK } from './plugins';

export const OFFLINE_MESSAGE = 'You are offline. Connect to the internet to do this — nothing was sent.';

/** Connectivity (Mobile PRD §4.4): the offline banner and the "mutations need a connection" rule read this. */
@Injectable({ providedIn: 'root' })
export class NetworkService {
  private readonly plugin = inject(NETWORK);
  private readonly zone = inject(NgZone);
  readonly online = signal(typeof navigator === 'undefined' ? true : navigator.onLine);

  async start(): Promise<void> {
    try {
      this.online.set((await this.plugin.getStatus()).connected);
      await this.plugin.addListener('networkStatusChange', s => this.zone.run(() => this.online.set(s.connected)));
    } catch {
      /* plugin unavailable: keep navigator.onLine */
    }
  }

  /** Mutations (create BC, claim benefit, profile changes…) are blocked offline with a clear message. */
  assertOnline(): void {
    if (!this.online()) {
      throw { failure: { status: 0, code: 'OFFLINE', message: OFFLINE_MESSAGE, fields: {}, network: true } };
    }
  }
}

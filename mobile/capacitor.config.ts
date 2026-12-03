import type { CapacitorConfig } from '@capacitor/cli';

/**
 * Digital Adashe member app (Mobile PRD §1.2, §6).
 * - HTTP goes through CapacitorHttp (native networking): no CORS on the API, and the access token never sits in a cookie.
 * - Cleartext HTTP is NOT allowed here; Android debug builds allow it only for the emulator / local hosts
 *   (android/app/src/debug/res/xml/network_security_config.xml). Release builds must use an https API (README).
 */
const config: CapacitorConfig = {
  appId: 'org.digitaladashe.member',
  appName: 'Digital Adashe',
  webDir: 'www',
  plugins: {
    CapacitorHttp: { enabled: true },
    SplashScreen: { launchShowDuration: 800, launchAutoHide: true, backgroundColor: '#0B6E4F', showSpinner: false },
    StatusBar: { backgroundColor: '#0B6E4F', style: 'DARK', overlaysWebView: false },
    Keyboard: { resize: 'body', resizeOnFullScreen: true },
    PushNotifications: { presentationOptions: ['badge', 'sound', 'alert'] },
  },
  android: { allowMixedContent: false },
  ios: { contentInset: 'never' },
};

export default config;

import { HttpContext, HttpContextToken } from '@angular/common/http';

/**
 * The caller shows this request's error itself (form field errors, an error inside an open SweetAlert2 dialog, an inline
 * error state). Without it, the interceptor shows the PRD's global "Unable to complete request" dialog (Web PRD §5.2).
 */
export const ERROR_HANDLED = new HttpContextToken<boolean>(() => false);
export const handled = () => new HttpContext().set(ERROR_HANDLED, true);

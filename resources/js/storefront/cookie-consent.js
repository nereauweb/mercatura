import { applyConsent } from './tracking-consent.js';

/**
 * Cookie consent banner: one cookie per purpose plus the one that records the
 * choice, then applyConsent() updates the signals and loads the container.
 * The banner overlays the page: it never pushes layout.
 */
export function cookieConsent(config) {
    return {
        visible: !config.decided,
        decided: config.decided,
        customizing: false,
        analytics: config.analytics,
        marketing: config.marketing,
        saved: { analytics: config.analytics, marketing: config.marketing },
        toast: '',

        setCookie(name, value) {
            const date = new Date();
            date.setTime(date.getTime() + config.lifetimeDays * 24 * 60 * 60 * 1000);
            document.cookie = `${name}=${encodeURIComponent(value)}; expires=${date.toUTCString()}; path=/`
                + (config.domain ? `; domain=${config.domain}` : '') + (config.secure ? '; secure' : '') + `; samesite=${config.sameSite}`;
        },

        choose(analytics, marketing) {
            this.setCookie(config.purposes.analytics, analytics ? '1' : '0');
            this.setCookie(config.purposes.marketing, marketing ? '1' : '0');
            this.setCookie(config.cookieName, config.version);
            this.saved = { analytics, marketing };
            this.decided = true;
            this.reset();
            applyConsent({ analytics, marketing }, config.gtmId);
            this.notify(analytics || marketing ? config.labels.saved : config.labels.essentialOnly);
        },

        // Closing without choosing refuses; once a choice exists it changes nothing.
        close() {
            if (this.decided) this.reset();
            else this.choose(false, false);
        },

        reopen() {
            this.customizing = true;
            this.visible = true;
        },

        reset() {
            Object.assign(this, this.saved);
            this.visible = false;
            this.customizing = false;
        },

        notify(message) {
            this.toast = message;
            setTimeout(() => { this.toast = ''; }, 4000);
        },
    };
}

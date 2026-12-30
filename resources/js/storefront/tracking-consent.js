/**
 * What a cookie choice does to Google Tag Manager (Consent Mode v2). The page
 * head (frontend.components.tracking.gtm) has already set every signal to
 * denied and loads the container by itself when the choice was made before;
 * this module covers the choice made on the page being viewed.
 */
export function consentSignals({ analytics, marketing }) {
    const ads = marketing ? 'granted' : 'denied';
    return { analytics_storage: analytics ? 'granted' : 'denied', ad_storage: ads, ad_user_data: ads, ad_personalization: ads };
}

// The container recognises a consent command only as an `arguments` object, like gtag() pushes.
function command() {
    return arguments;
}

export function applyConsent(choice, gtmId, win = window, doc = document) {
    const tracking = win.mercaturaTracking;
    if (!tracking) return;
    const signals = consentSignals(choice);
    if (tracking.loaded) {
        win.gtag('consent', 'update', signals);
        return;
    }
    if (!gtmId || (!choice.analytics && !choice.marketing)) return;
    // The events of this page are already queued: the choice and the container's start go before
    // them, right after the default, or they would be processed as denied.
    const queue = win.dataLayer;
    const position = queue.findIndex((entry) => entry && entry[0] === 'consent' && entry[1] === 'default') + 1;
    queue.splice(position, 0, command('consent', 'update', signals), { 'gtm.start': new Date().getTime(), event: 'gtm.js' });
    const script = doc.createElement('script');
    script.async = true;
    script.src = `https://www.googletagmanager.com/gtm.js?id=${encodeURIComponent(gtmId)}`;
    doc.head.appendChild(script);
    tracking.loaded = true;
    tracking.remember();
}

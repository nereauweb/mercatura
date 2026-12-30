{{-- @mercatura-view frontend.components.tracking.gtm @version 2 --}}
{{-- Google Tag Manager with Consent Mode v2. part="head": the dataLayer, every signal denied by default, the
     mercaturaTracking queue and, only when this visitor's consent allows it, the choice and the loader.
     Basic mode (config gtm.consent_mode): no consent, no loader; the banner loads the container on acceptance
     (resources/js/storefront/tracking-consent.js). Advanced: always loaded; part="body" adds its noscript frame. --}}
@props(['part' => 'head'])
@php
    $container = config('gtm.container_id');
    $consent = \App\Support\Tracking\CookieConsent::from(request());
    $loads = $consent->loadsTagManager();
    $denied = ['analytics_storage' => 'denied', 'ad_storage' => 'denied', 'ad_user_data' => 'denied', 'ad_personalization' => 'denied'];
@endphp
@if($part === 'head')
<script>
window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments);}
gtag('consent','default',@json($denied));
{{-- track(event, key): with a key the event goes to the container once per browser. The keys already handed over are stored only after the container has loaded, so after consent. --}}
window.mercaturaTracking={loaded:false,keys:[],sent:function(){try{return JSON.parse(localStorage.getItem('mercatura_tracked'))||[]}catch(e){return[]}},remember:function(){if(!this.keys.length)return;try{localStorage.setItem('mercatura_tracked',JSON.stringify(this.sent().concat(this.keys).slice(-20)))}catch(e){}this.keys=[]},track:function(event,key){if(key){if(this.keys.indexOf(key)>-1||this.sent().indexOf(key)>-1)return false;this.keys.push(key)}dataLayer.push({ecommerce:null});dataLayer.push(event);if(this.loaded)this.remember();return true}};
@if($loads)
@if($consent->any())
gtag('consent','update',@json($consent->signals()));
@endif
(function(w,d,s,l,i){w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s);j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+encodeURIComponent(i);f.parentNode.insertBefore(j,f);w.mercaturaTracking.loaded=true;})(window,document,'script','dataLayer',@json($container));
@endif
</script>
@elseif($loads && \App\Support\Tracking\CookieConsent::advanced())
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id={{ $container }}" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>
@endif

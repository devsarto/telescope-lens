// The front end of an imaginary shop.
import * as Sentry from '@sentry/browser';
import { Checkout, applyCoupon } from './checkout';
import { readTotal } from './money';

const { dsn, api, release } = window.shop;
Sentry.init({
    dsn,
    release,
    environment: 'production',
    integrations: [Sentry.browserTracingIntegration()],
    tracesSampleRate: 1,
    tracePropagationTargets: [api],
});

async function visit() {
    history.pushState({}, '', '/checkout');
    await fetch(`${api}/orders/7`);

    const checkout = new Checkout(api);
    document.querySelector('#pay').addEventListener('click', () => checkout.pay({ id: 7 }));
    document.querySelector('#pay').click();
    setTimeout(() => applyCoupon({ id: 7 }, 'SPRING'), 50);
    setTimeout(async () => {
        const { countStock } = await import('./pages/stock');
        countStock(null);
    }, 100);
    setTimeout(() => readTotal('12 €'), 150);
}

visit();

// A page of an imaginary shop. All names, numbers and secrets here are made up.
import * as Sentry from '@sentry/browser';

const { dsn, api } = window.shop;

Sentry.init({
    dsn,
    release: '1.4.0',
    environment: 'production',
    integrations: [Sentry.browserTracingIntegration()],
    tracesSampleRate: 1,
    tracePropagationTargets: [api],
    propagateTraceparent: true, // the header a server reads the trace id from
});
Sentry.setUser({ id: '42', email: 'ada@example.com', username: 'ada', ip_address: '203.0.113.7' });

function payOrder(order) {
    return order.lines.total;
}

async function visit() {
    console.warn('signed in as ada@example.com');
    await fetch(`${api}/orders/7?token=made-up-secret`);
    history.pushState({}, '', '/checkout?coupon=made-up-secret');

    const pay = document.querySelector('#pay');
    pay.addEventListener('click', () => payOrder({}));
    pay.click();

    setTimeout(() => Promise.reject(new RangeError('no stock left for ada@example.com')), 50);
    setTimeout(() => {
        const cause = new TypeError('https://shop.example.com/api/pay?key=made-up-secret did not answer');
        Sentry.captureException(new Error('payment failed', { cause }));
    }, 100);
    setTimeout(() => Sentry.captureMessage('the visitor left the checkout'), 150);
}

visit();

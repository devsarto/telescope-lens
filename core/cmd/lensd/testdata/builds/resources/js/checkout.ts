import { readTotal } from './money';

interface Order { id: number; lines?: { total: string }[] }

export class Checkout {
    private orders: Order[] = [];

    constructor(private readonly api: string) {}

    pay(order: Order): number {
        this.orders.push(order);
        const first = order.lines![0];
        return readTotal(first.total);
    }

    get address(): string {
        return `${this.api}/orders/${this.orders.length ? 'many' : 'none'}`;
    }
}

export const applyCoupon = (order: Order, code: string): Order => {
    if (!order.lines) {
        throw new RangeError('this order takes no coupon', { cause: code });
    }
    return order;
};

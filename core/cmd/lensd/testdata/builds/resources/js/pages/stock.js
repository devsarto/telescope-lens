export function countStock(shelves) {
    return shelves.reduce((sum, shelf) => sum + shelf.items.length, 0);
}

/**
 * The part of Laravel's `LengthAwarePaginator` JSON a console list reads: the
 * rows under `data` and the page counters. The rows themselves are the
 * generated `Konventix.*` Data type of the controller's `->through(...)`.
 */
export interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
    from: number | null;
    to: number | null;
}

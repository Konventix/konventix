<?php

declare(strict_types=1);

namespace Konventix\Platform\Sales;

/**
 * Where one publicly offered ticket type stands (D-PUB-01, #757), in the four
 * words a listing can honestly say. The same states the public event page
 * shows for a type: not yet on sale, on sale, no place left, sale over.
 */
enum TicketAvailability: string
{
    case BeforeSale = 'before-sale';
    case OnSale = 'on-sale';
    case SoldOut = 'sold-out';
    case SaleOver = 'sale-over';
}

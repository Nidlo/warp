<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What an order timeline entry records. The first group is written to
 * order_activities; the rest are read from status moves and assignments.
 */
enum OrderActivityKind: string
{
    case BlueprintEdited = 'blueprint_edited';
    case PriceChanged = 'price_changed';
    case BudgetChanged = 'budget_changed';
    case DeadlineChanged = 'deadline_changed';
    case StartChanged = 'start_changed';
    case ClientChanged = 'client_changed';
    case ItemAdded = 'item_added';
    case ItemRemoved = 'item_removed';
    case ItemPurchased = 'item_purchased';
    case CallLogged = 'call_logged';

    case StageMoved = 'stage_moved';
    case CheckIn = 'check_in';
    case Approval = 'approval';
    case ChangeRequest = 'change_request';
    case Assigned = 'assigned';
    case Released = 'released';
    case HandedOff = 'handed_off';

    public function isMoney(): bool
    {
        return in_array($this, [self::PriceChanged, self::BudgetChanged], true);
    }

    public function isCostBook(): bool
    {
        return in_array($this, [self::ItemAdded, self::ItemRemoved, self::ItemPurchased], true);
    }
}

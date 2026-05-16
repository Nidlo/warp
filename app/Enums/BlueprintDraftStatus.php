<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Lifecycle of a pre-order blueprint draft.
 *
 *   draft     - being authored by the initiator, not yet sent
 *   shared    - sent to the other party, awaiting their move
 *   revised   - the other party countered with edits; back to first party
 *   accepted  - both sides agree on the current revision
 *   converted - turned into a real pending Order (terminal)
 *   withdrawn - initiator pulled it before agreement (terminal)
 *   declined  - the other party rejected it (terminal)
 *
 * `shared` and `revised` are functionally the "ball is in someone's court"
 * states; current_turn on the draft says whose. Only `accepted` can be
 * converted. The three terminal states are immutable.
 */
enum BlueprintDraftStatus: string
{
    case Draft = 'draft';
    case Shared = 'shared';
    case Revised = 'revised';
    case Accepted = 'accepted';
    case Converted = 'converted';
    case Withdrawn = 'withdrawn';
    case Declined = 'declined';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Converted, self::Withdrawn, self::Declined], true);
    }

    /**
     * States where the draft is actively in negotiation (either party may
     * still revise / accept / withdraw / decline depending on the turn).
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Draft, self::Shared, self::Revised], true);
    }
}

<?php

declare(strict_types=1);

namespace TraitX;

/** How a decision was reached. See SPEC.md §6. */
enum Reason: string
{
    /** A policy in the chain matched and its action is being enforced. */
    case PolicyMatch = 'policy_match';

    /** A policy matched but is deployed pass-through, so nothing is enforced. */
    case Shadow = 'shadow';

    /** No policy action; the score crossed a configured threshold. */
    case ScoreThreshold = 'score_threshold';

    /** No policy action; a configured signal escalated the decision. */
    case SignalOverride = 'signal_override';

    /** Nothing matched and the score is below every threshold. */
    case NoMatch = 'no_match';

    /** The Risk API could not be reached or failed; failureMode applied. */
    case Degraded = 'degraded';

    /** The Risk API rejected the request; clientErrorMode applied. */
    case ClientError = 'client_error';
}

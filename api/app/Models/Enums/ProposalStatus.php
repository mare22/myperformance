<?php

namespace App\Models\Enums;

/** An AI proposal waits for the user; nothing changes until it is accepted. */
enum ProposalStatus: string
{
    use EnumValues;

    case Pending = 'pending';
    case Accepted = 'accepted';
    case Rejected = 'rejected';
    case Superseded = 'superseded';
}

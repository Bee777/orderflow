<?php

namespace App\Enums;

enum Consistency: string
{
    /** Read the primary: includes every committed write. */
    case Strong = 'strong';

    /** Read a replica: may miss recent writes. */
    case Eventual = 'eventual';
}

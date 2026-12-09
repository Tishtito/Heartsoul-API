<?php

namespace App\Enums;

enum LearnerStatus: string
{
    case Active = 'active';
    case Transferred = 'transferred';
    case Left = 'left';
}

<?php

namespace App\Enums;

enum RegisterStatus: string
{
    case Draft = 'draft';
    case Signed = 'signed';
}

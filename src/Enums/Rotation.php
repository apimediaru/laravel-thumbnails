<?php

namespace ApiMedia\Thumbnails\Enums;

enum Rotation: int
{
    case Clockwise90 = 90;
    case HalfTurn = 180;
    case Counterclockwise90 = 270;
}

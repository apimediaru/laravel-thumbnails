<?php

namespace ApiMedia\Thumbnails;

enum Rotation: int
{
    case Clockwise90 = 90;
    case HalfTurn = 180;
    case Counterclockwise90 = 270;
}

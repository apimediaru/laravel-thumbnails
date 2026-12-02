<?php

namespace ApiMedia\Thumbnails\Enums;

enum Position: string
{
    case Center = 'center';
    case Left = 'left';
    case Right = 'right';
    case Top = 'top';
    case Bottom = 'bottom';
    case TopLeft = 'top-left';
    case TopRight = 'top-right';
    case BottomLeft = 'bottom-left';
    case BottomRight = 'bottom-right';

    /** @return array{float,float} */
    public function percentages(): array
    {
        $x = match ($this) {
            self::TopLeft, self::Left, self::BottomLeft => 0.0,
            self::TopRight, self::Right, self::BottomRight => 100.0,
            default => 50.0,
        };
        $y = match ($this) {
            self::TopLeft, self::Top, self::TopRight => 0.0,
            self::BottomLeft, self::Bottom, self::BottomRight => 100.0,
            default => 50.0,
        };

        return [$x, $y];
    }
}

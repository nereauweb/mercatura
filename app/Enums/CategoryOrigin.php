<?php

declare(strict_types=1);

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/** category_product.origin: who put the product in the category. The import never touches a manual row. */
enum CategoryOrigin: string implements HasColor, HasLabel
{
    case Import = 'import';
    case Manual = 'manual';

    public function getLabel(): string
    {
        return __('admin.catalog.category_origin.'.$this->value);
    }

    public function getColor(): string
    {
        return $this === self::Import ? 'gray' : 'info';
    }
}

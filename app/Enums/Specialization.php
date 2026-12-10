<?php

declare(strict_types=1);

namespace App\Enums;

enum Specialization: string
{
    case KabaAndSlit = 'Kaba and Slit';
    case Agbada = 'Agbada';
    case WeddingDress = 'Wedding Dress';
    case SuitTuxedo = 'Suit/Tuxedo';
    case CasualWear = 'Casual Wear';
    case ChildrensClothing = "Children's Clothing";
    case SchoolUniforms = 'School Uniforms';
    case CorporateWear = 'Corporate Wear';
    case TraditionalKente = 'Traditional/Kente';
    case AnkaraStyles = 'Ankara Styles';
    case EveningGown = 'Evening Gown';
    case Jumpsuit = 'Jumpsuit';
    case ShirtBlouse = 'Shirt/Blouse';
    case TrousersSkirt = 'Trousers/Skirt';
    case FuneralCloth = 'Funeral Cloth';
    case ChurchChoirUniforms = 'Church/Choir Uniforms';
    case Athleisure = 'Athleisure';
    case AlterationsRepairs = 'Alterations/Repairs';

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_map(fn (self $case) => $case->value, self::cases());
    }

    /**
     * Quick filter chips - the most popular subset shown on the home screen.
     *
     * @return string[]
     */
    public static function quickFilterValues(): array
    {
        return [
            self::KabaAndSlit->value,
            self::WeddingDress->value,
            self::SuitTuxedo->value,
            self::AnkaraStyles->value,
            self::AlterationsRepairs->value,
            self::TraditionalKente->value,
            self::ChildrensClothing->value,
        ];
    }
}

<?php

declare(strict_types=1);

namespace Marko\Validation\Validation;

use Marko\Validation\Contracts\RuleInterface;
use Marko\Validation\Rules\Accepted;
use Marko\Validation\Rules\After;
use Marko\Validation\Rules\AfterOrEqual;
use Marko\Validation\Rules\Alpha;
use Marko\Validation\Rules\AlphaNumeric;
use Marko\Validation\Rules\ArrayType;
use Marko\Validation\Rules\Before;
use Marko\Validation\Rules\BeforeOrEqual;
use Marko\Validation\Rules\Between;
use Marko\Validation\Rules\Boolean;
use Marko\Validation\Rules\Confirmed;
use Marko\Validation\Rules\Date;
use Marko\Validation\Rules\Declined;
use Marko\Validation\Rules\Different;
use Marko\Validation\Rules\Digits;
use Marko\Validation\Rules\DigitsBetween;
use Marko\Validation\Rules\Distinct;
use Marko\Validation\Rules\Email;
use Marko\Validation\Rules\Enum;
use Marko\Validation\Rules\Exists;
use Marko\Validation\Rules\File;
use Marko\Validation\Rules\Image;
use Marko\Validation\Rules\In;
use Marko\Validation\Rules\Integer;
use Marko\Validation\Rules\Json;
use Marko\Validation\Rules\ListType;
use Marko\Validation\Rules\Max;
use Marko\Validation\Rules\MaxSize;
use Marko\Validation\Rules\Mimes;
use Marko\Validation\Rules\MimeTypes;
use Marko\Validation\Rules\Min;
use Marko\Validation\Rules\MinSize;
use Marko\Validation\Rules\NotIn;
use Marko\Validation\Rules\Nullable;
use Marko\Validation\Rules\Numeric;
use Marko\Validation\Rules\Present;
use Marko\Validation\Rules\Prohibited;
use Marko\Validation\Rules\Regex;
use Marko\Validation\Rules\Required;
use Marko\Validation\Rules\RequiredIf;
use Marko\Validation\Rules\RequiredUnless;
use Marko\Validation\Rules\RequiredWith;
use Marko\Validation\Rules\RequiredWithout;
use Marko\Validation\Rules\Same;
use Marko\Validation\Rules\Size;
use Marko\Validation\Rules\Sometimes;
use Marko\Validation\Rules\StringType;
use Marko\Validation\Rules\Ulid;
use Marko\Validation\Rules\Unique;
use Marko\Validation\Rules\Url;
use Marko\Validation\Rules\Uuid;

/**
 * The name a rule goes by in custom messages and `ValidationErrors::failedRules()`: the short
 * name of a built-in rule (`required`, however it was written), the class name of any other
 * rule. The match is on the exact class, so an app class that extends a built-in rule is named
 * after itself.
 */
class RuleName
{
    private const array NAMES = [
        Accepted::class => 'accepted',
        After::class => 'after',
        AfterOrEqual::class => 'after_or_equal',
        Alpha::class => 'alpha',
        AlphaNumeric::class => 'alpha_num',
        ArrayType::class => 'array',
        Before::class => 'before',
        BeforeOrEqual::class => 'before_or_equal',
        Between::class => 'between',
        Boolean::class => 'boolean',
        Confirmed::class => 'confirmed',
        Date::class => 'date',
        Declined::class => 'declined',
        Different::class => 'different',
        Digits::class => 'digits',
        DigitsBetween::class => 'digits_between',
        Distinct::class => 'distinct',
        Email::class => 'email',
        Enum::class => 'enum',
        Exists::class => 'exists',
        File::class => 'file',
        Image::class => 'image',
        In::class => 'in',
        Integer::class => 'integer',
        Json::class => 'json',
        ListType::class => 'list',
        Max::class => 'max',
        MaxSize::class => 'max_size',
        Mimes::class => 'mimes',
        MimeTypes::class => 'mimetypes',
        Min::class => 'min',
        MinSize::class => 'min_size',
        NotIn::class => 'not_in',
        Nullable::class => 'nullable',
        Numeric::class => 'numeric',
        Present::class => 'present',
        Prohibited::class => 'prohibited',
        Regex::class => 'regex',
        Required::class => 'required',
        RequiredIf::class => 'required_if',
        RequiredUnless::class => 'required_unless',
        RequiredWith::class => 'required_with',
        RequiredWithout::class => 'required_without',
        Same::class => 'same',
        Size::class => 'size',
        Sometimes::class => 'sometimes',
        StringType::class => 'string',
        Ulid::class => 'ulid',
        Unique::class => 'unique',
        Url::class => 'url',
        Uuid::class => 'uuid',
    ];

    public static function of(
        RuleInterface $rule,
    ): string {
        return self::NAMES[$rule::class] ?? $rule::class;
    }
}

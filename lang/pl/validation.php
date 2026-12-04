<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | The following language lines contain the default error messages used by
    | the validator class. Some of these rules have multiple versions such
    | such as the size rules. Feel free to tweak each of these messages.
    |
    */

    'accepted'             => ':attribute musi zostać zaakceptowany.',
    'active_url'           => ':attribute jest nieprawidłowym adresem URL.',
    'after'                => ':attribute musi być datą późniejszą od :date.',
    'alpha'                => ':attribute może zawierać jedynie litery.',
    'alpha_dash'           => ':attribute może zawierać jedynie litery, cyfry i myślniki.',
    'alpha_num'            => ':attribute może zawierać jedynie litery i cyfry.',
    'array'                => ':attribute musi być tablicą.',
    'before'               => ':attribute musi być datą wcześniejszą od :date.',
    'between'              => [
        'numeric' => ':attribute musi zawierać się w granicach :min - :max.',
        'file'    => ':attribute musi zawierać się w granicach :min - :max kilobajtów.',
        'string'  => ':attribute musi zawierać się w granicach :min - :max znaków.',
        'array'   => ':attribute musi składać się z :min - :max elementów.',
    ],
    'boolean'              => ':attribute musi mieć wartość prawda albo fałsz',
    'confirmed'            => 'Potwierdzenie :attribute nie zgadza się.',
    'date'                 => ':attribute nie jest prawidłową datą.',
    'date_format'          => ':attribute nie jest w formacie :format.',
    'different'            => ':attribute oraz :other muszą się różnić.',
    'digits'               => ':attribute musi składać się z :digits cyfr.',
    'digits_between'       => ':attribute musi mieć od :min do :max cyfr.',
    'email'                => 'Format :attribute jest nieprawidłowy.',
    'exists'               => 'Zaznaczony :attribute jest nieprawidłowy.',
    'filled'               => 'Pole :attribute jest wymagane.',
    'image'                => ':attribute musi być obrazkiem.',
    'in'                   => 'Zaznaczony :attribute jest nieprawidłowy.',
    'integer'              => ':attribute musi być liczbą całkowitą.',
    'ip'                   => ':attribute musi być prawidłowym adresem IP.',
    'json'                 => 'Pole :attribute musi zawierać poprawny tekst w formacie JSON.',
    'max'                  => [
        'numeric' => ':attribute nie może być większy niż :max.',
        'file'    => ':attribute nie może być większy niż :max kilobajtów.',
        'string'  => ':attribute nie może być dłuższy niż :max znaków.',
        'array'   => ':attribute nie może mieć więcej niż :max elementów.',
    ],
    'mimes'                => ':attribute musi być plikiem typu :values.',
    'min'                  => [
        'numeric' => ':attribute musi być nie mniejszy od :min.',
        'file'    => ':attribute musi mieć przynajmniej :min kilobajtów.',
        'string'  => 'Pole „:attribute” musi zawierać co najmniej :min znaków.',
        'array'   => ':attribute musi mieć przynajmniej :min elementów.',
    ],
    'not_in'               => 'Zaznaczony :attribute jest nieprawidłowy.',
    'numeric'              => ':attribute musi być liczbą.',
    'regex'                => 'Pole „:attribute” ma nieprawidłowy format.',
    'required'             => 'Pole :attribute jest wymagane.',
    'required_if'          => 'Pole :attribute jest wymagane gdy :other jest :value.',
    'required_unless'      => 'Pole „:attribute” jest wymagane, chyba że pole „:other” ma jedną z wartości: :values.',
    'required_with'        => 'Pole :attribute jest wymagane gdy :values jest obecny.',
    'required_with_all'    => 'Pole :attribute jest wymagane gdy :values jest obecny.',
    'required_without'     => 'Pole :attribute jest wymagane gdy :values nie jest obecny.',
    'required_without_all' => 'Pole :attribute jest wymagane gdy żadne z :values nie są obecne.',
    'same'                 => 'Wartości w polach „:attribute” i „:other” muszą być jednakowe.',
    'size'                 => [
        'numeric' => ':attribute musi mieć :size.',
        'file'    => ':attribute musi mieć :size kilobajtów.',
        'string'  => ':attribute musi mieć :size znaków.',
        'array'   => ':attribute musi zawierać :size elementów.',
    ],
    'string'               => 'The :attribute must be a string.',
    'timezone'             => ':attribute musi być prawidłową strefą czasową.',
    'unique'               => 'Taki :attribute już występuje.',
    'url'                  => 'Format :attribute jest nieprawidłowy.',

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Language Lines
    |--------------------------------------------------------------------------
    |
    | Here you may specify custom validation messages for attributes using the
    | convention "attribute.rule" to name the lines. This makes it quick to
    | specify a specific custom language line for a given attribute rule.
    |
    */

    'custom'               => [
        'attribute-name' => [
            'rule-name' => 'custom-message',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom Validation Attributes
    |--------------------------------------------------------------------------
    |
    | The following language lines are used to swap attribute place-holders
    | with something more reader friendly such as E-Mail Address instead
    | of "email". This simply helps us make messages a little cleaner.
    |
    */

    'attributes'           => [
        //
    ],

    'accepted_if'     => 'Pole :attribute musi zostać zaakceptowane, gdy :other wynosi :value.',
    'after_or_equal'  => 'Pole :attribute musi być datą późniejszą lub równą :date.',
    'any_of'          => 'Pole :attribute jest nieprawidłowe.',
    'ascii'           => 'Pole :attribute może zawierać wyłącznie jednobajtowe znaki alfanumeryczne i symbole.',
    'before_or_equal' => 'Pole :attribute musi być datą wcześniejszą lub równą :date.',
    'can'              => 'Pole :attribute zawiera nieautoryzowaną wartość.',
    'contains'         => 'W polu :attribute brakuje wymaganej wartości.',
    'current_password' => 'Hasło jest nieprawidłowe.',
    'date_equals'       => 'Pole :attribute musi być datą równą :date.',
    'decimal'           => 'Pole :attribute musi zawierać :decimal miejsc dziesiętnych.',
    'declined'          => 'Pole :attribute należy odrzucić.',
    'declined_if'       => 'Pole :attribute należy odrzucić, jeśli :other wynosi :value.',
    'dimensions'        => 'Pole :attribute ma nieprawidłowe wymiary obrazu.',
    'distinct'          => 'Pole :attribute ma zduplikowaną wartość.',
    'doesnt_contain'    => 'Pole :attribute nie może zawierać żadnego z poniższych: :values.',
    'doesnt_end_with'   => 'Pole :attribute nie może kończyć się jednym z poniższych znaków: :values.',
    'doesnt_start_with' => 'Pole :attribute nie może zaczynać się od jednego z następujących znaków: :values.',
    'encoding'          => 'Pole :attribute musi być zakodowane w :encoding.',
    'ends_with'         => 'Pole :attribute musi kończyć się jednym z poniższych: :values.',
    'enum'              => 'Wybrany :attribute jest nieprawidłowy.',
    'extensions'        => 'Pole :attribute musi mieć jedno z następujących rozszerzeń: :values.',
    'file'              => 'Pole :attribute musi być plikiem.',
    'gt'                => [
        'array'   => 'Pole :attribute musi zawierać więcej niż :value elementów.',
        'file'    => 'Pole :attribute musi być większe niż :value kilobajtów.',
        'numeric' => 'Pole :attribute musi być większe niż :value.',
        'string'  => 'Pole :attribute musi mieć więcej niż :value znaków.',
    ],
    'gte' => [
        'array'   => 'Pole :attribute musi zawierać :value lub więcej elementów.',
        'file'    => 'Pole :attribute musi być większe lub równe :value kilobajtów.',
        'numeric' => 'Pole :attribute musi być większe lub równe :value.',
        'string'  => 'Pole :attribute musi być większe lub równe :value znaków.',
    ],
    'hex_color'     => 'Pole :attribute musi mieć prawidłowy kolor szesnastkowy.',
    'in_array'      => 'Pole :attribute musi istnieć w :other.',
    'in_array_keys' => 'Pole :attribute musi zawierać przynajmniej jeden z poniższych kluczy: :values.',
    'ipv4'          => 'Pole :attribute musi być prawidłowym adresem IPv4.',
    'ipv6'          => 'Pole :attribute musi być prawidłowym adresem IPv6.',
    'list'          => 'Pole :attribute musi być listą.',
    'lowercase'     => 'Pole :attribute musi być pisane małymi literami.',
    'lt'            => [
        'array'   => 'Pole :attribute musi zawierać mniej niż :value elementów.',
        'file'    => 'Pole :attribute musi być mniejsze niż :value kilobajtów.',
        'numeric' => 'Pole :attribute musi być mniejsze niż :value.',
        'string'  => 'Pole :attribute musi mieć mniej niż :value znaków.',
    ],
    'lte' => [
        'array'   => 'Pole :attribute nie może zawierać więcej niż :value elementów.',
        'file'    => 'Pole :attribute musi być mniejsze lub równe :value kilobajtów.',
        'numeric' => 'Pole :attribute musi być mniejsze lub równe :value.',
        'string'  => 'Pole :attribute musi mieć mniej niż :value znaków.',
    ],
    'mac_address' => 'Pole :attribute musi być prawidłowym adresem MAC.',
    'max_digits' => 'Pole :attribute nie może zawierać więcej niż :max cyfr.',
    'mimetypes'  => 'Pole :attribute musi być plikiem typu: :values.',
    'min_digits'       => 'Pole :attribute musi zawierać co najmniej :min cyfr.',
    'missing'          => 'Musi brakować pola :attribute.',
    'missing_if'       => 'Jeśli :other ma wartość :value, musi brakować pola :attribute.',
    'missing_unless'   => 'Pole :attribute musi brakować, chyba że :other to :value.',
    'missing_with'     => 'Jeśli występuje :values, musi brakować pola :attribute.',
    'missing_with_all' => 'Pole :attribute musi brakować, jeśli obecne są :values.',
    'multiple_of'      => 'Pole :attribute musi być wielokrotnością :value.',
    'not_regex'        => 'Format pola :attribute jest nieprawidłowy.',
    'password'         => [
        'letters'       => 'Pole :attribute musi zawierać co najmniej jedną literę.',
        'mixed'         => 'Pole :attribute musi zawierać co najmniej jedną wielką i jedną małą literę.',
        'numbers'       => 'Pole :attribute musi zawierać co najmniej jedną liczbę.',
        'symbols'       => 'Pole :attribute musi zawierać przynajmniej jeden symbol.',
        'uncompromised' => 'Podany :attribute pojawił się w wyniku wycieku danych. Proszę wybrać inny :attribute.',
    ],
    'present'                => 'Pole :attribute musi być obecne.',
    'present_if'             => 'Pole :attribute musi być obecne, gdy :other wynosi :value.',
    'present_unless'         => 'Pole :attribute musi być obecne, chyba że :other to :value.',
    'present_with'           => 'Pole :attribute musi być obecne, gdy obecne jest :values.',
    'present_with_all'       => 'Pole :attribute musi być obecne, gdy obecne jest :values.',
    'prohibited'             => 'Pole :attribute jest zabronione.',
    'prohibited_if'          => 'Pole :attribute jest zabronione, gdy :other ma wartość :value.',
    'prohibited_if_accepted' => 'Pole :attribute jest zabronione w przypadku zaakceptowania :other.',
    'prohibited_if_declined' => 'Pole :attribute jest zabronione w przypadku odrzucenia :other.',
    'prohibited_unless'      => 'Pole :attribute jest zabronione, chyba że :other znajduje się w :values.',
    'prohibits'              => 'Pole :attribute zabrania obecności :other.',
    'required_array_keys'    => 'Pole :attribute musi zawierać wpisy dla: :values.',
    'required_if_accepted'   => 'Pole :attribute jest wymagane w przypadku akceptacji :other.',
    'required_if_declined'   => 'Pole :attribute jest wymagane w przypadku odrzucenia :other.',
    'starts_with' => 'Pole :attribute musi zaczynać się od jednego z poniższych: :values.',
    'ulid'        => 'Pole :attribute musi być prawidłowym identyfikatorem ULID.',
    'uploaded'    => 'Nie udało się przesłać pliku :attribute.',
    'uppercase'   => 'Pole :attribute musi być pisane wielkimi literami.',
    'uuid'        => 'Pole :attribute musi być prawidłowym identyfikatorem UUID.',
];

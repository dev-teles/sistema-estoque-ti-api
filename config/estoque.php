<?php

return [

    // As datas são gravadas em UTC; relatórios e filtros por dia/mês usam este fuso.
    'fuso_horario' => env('ESTOQUE_FUSO_HORARIO', 'America/Sao_Paulo'),

    // Exige HTTPS também fora de produção (em produção é sempre exigido).
    'force_https' => filter_var(env('FORCE_HTTPS', false), FILTER_VALIDATE_BOOLEAN),

];

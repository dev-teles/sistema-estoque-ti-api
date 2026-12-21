<?php

return [

    /*
    | Proxies cujo X-Forwarded-* é aceite (IPs/CIDRs separados por vírgula, ou "private_ranges").
    | Vazio = nenhum: o cabeçalho é ignorado, pois qualquer cliente pode forjá-lo.
    */
    'proxies' => env('TRUSTED_PROXIES') ?: null,

];

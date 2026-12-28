<?php

return [
    'defaults' => ['guard' => 'api'],

    // The "api-token" driver is registered in AppServiceProvider.
    'guards' => ['api' => ['driver' => 'api-token']],
];

<?php

return [
    // Explicit pilot opt-in. Turning this off prevents NEW activations only;
    // already activated positions always remain protected by the allocator.
    'lot_activation_enabled' => env('INVENTORY_LOT_ACTIVATION_ENABLED', false),
];

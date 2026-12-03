<?php

return [
    'delete_blocked' => 'Deletion is not allowed',
    'delete_visible' => ':item cannot be deleted: partner portal visibility is enabled for its model. Disable the model’s “Visible on partner portal” flag first.',
    'delete_ordered' => ':item cannot be deleted: an order references it or one of its SKUs (including assortment components). Order history must be preserved.',
    'delete_failed' => 'Deletion failed; all selected records have been preserved.',
    'delete_batch_hint' => 'Ordered or partner-visible models, colors and SKUs cannot be deleted. If any selected record is protected, none of the selected records will be deleted.',
];

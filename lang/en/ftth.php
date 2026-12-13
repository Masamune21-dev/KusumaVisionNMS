<?php

// Backend messages for FTTH inventory (OTB/ODC/ODP): FtthNodeService, FtthPortService,
// FtthNodeController. ID: lang/id/ftth.php.
return [
    'invalid_type' => 'Unknown FTTH device type.',
    'olt_port_required' => 'The OLT PON port is required when the fiber source is an OLT.',
    'olt_change_blocked' => 'The OLT cannot be changed while the device still has links. Detach them first.',
    'port_count_required' => 'Port capacity is required for OTB/ODC.',

    'parent_self' => 'A device cannot be its own parent.',
    'parent_other_olt' => 'The parent must belong to the same OLT.',
    'parent_cannot_be_odp' => 'An ODP cannot be a parent. Choose an OTB or ODC.',
    'parent_wrong_order' => 'Invalid parent order (OTB → ODC → ODP).',
    'parent_cycle' => 'The selected parent creates a loop in the path.',
    'parent_port_out_of_range' => 'The parent port exceeds capacity (max :max ports).',
    'parent_port_occupied' => 'Port :port on the parent is already used by another device.',
    'parent_port_unavailable' => 'Port :port on the parent is reserved/broken.',

    'port_shrink_blocked' => 'Capacity cannot be reduced: ports :ports are still used/reserved.',
    'port_still_linked' => 'The port is still linked. Detach it before marking it free.',

    'flash_saved' => ':type saved.',
    'flash_updated' => ':type updated.',
    'flash_deleted' => ':type deleted.',
    'flash_port_updated' => 'Port :port updated.',
    'flash_photo_saved' => 'Documentation photo saved.',
    'flash_photo_deleted' => 'Documentation photo deleted.',
    'flash_color_updated' => 'Pin color updated.',
    'source_incomplete' => 'Fill OLT, slot, and PON port together (or clear all).',
    'invalid_olt' => 'Source OLT not found or outside your access.',
    'source_node_required' => 'Choose the source device first.',
    'source_label_required' => 'Write the source description first.',
    'source_node_self' => 'A device cannot be its own source.',
    'source_node_cycle' => 'The selected source creates a loop in the path.',
    'child_other_olt' => 'This device belongs to another OLT — pick one on the same OLT as the port source.',
    'child_other_pon' => 'This device is on PON :child while this port source is PON :parent.',
    'flash_child_added' => ':name added under :parent.',
    'flash_child_removed' => 'Device detached from its parent.',
];

<?php

/**
 * Cable route errors (used by MapCableController from FtthCableService).
 */
return [
    'cable_error_geometry_invalid' => 'Invalid cable route. Make sure every vertex has valid coordinates.',
    'cable_error_geometry_too_short' => 'A cable route needs at least 2 vertices.',
    'cable_error_geometry_too_long' => 'Cable route is too long (2000 vertices max).',
    'cable_error_core_out_of_range' => 'Core number is outside this cable capacity.',
    'cable_error_core_connected' => 'This core is already connected through topology — remove it from the topology side, not the manual mark.',
    'cable_error_core_status_invalid' => 'Unknown core status.',
    'cable_error_core_onu_invalid' => 'The customer (ONU) data is invalid or outside your access.',

    'splice_end_ambiguous' => 'One side of a splice may be a cable core OR a device port, not both.',
    'splice_end_missing' => 'Each side needs a cable core or a device port.',
    'splice_cable_not_found' => 'The selected cable was not found or is outside your access.',
    'splice_node_not_found' => 'The selected device was not found or is outside your access.',
    'splice_core_required' => 'A core number is required for a cable side.',
    'splice_core_out_of_range' => 'Core number exceeds the cable capacity.',
    'splice_port_out_of_range' => 'Port number exceeds the device capacity.',
    'splice_needs_cable' => 'A splice must involve at least one cable core. Device-to-device links belong to the topology.',
    'splice_same_end' => 'Both sides cannot be the same end.',
    'splice_duplicate' => 'A splice for this pair of ends already exists.',
    'splice_core_full' => 'This core already has two splices (both fibre ends). Remove one first.',
];

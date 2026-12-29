<?php

declare(strict_types=1);

return [
    'export.import_empty' => 'The export contains no posts — nothing to import.',
    'export.import_bad_file' => 'The file cannot be read or is too large.',
    'export.import_bad_json' => 'export.json is corrupted.',
    'export.import_wrong_format' => 'This is not an export of this engine.',
    'export.import_newer_format' => 'The export was created by a newer engine version.',
    'export.import_failed' => 'Import aborted, changes rolled back.',
    'export.import_settings_skipped' => 'Site settings were not imported: they are absent or contain secrets.',
    'export.import_role_reduced' => 'A user role from the archive was reduced: only an administrator can assign roles.',
    'export.import_unknown_type' => 'A post of an unknown type was skipped.',
    'export.import_term_ambiguous' => 'An old archive term link has no language or ID — a default variant was chosen, review the terms.',
    'export.import_password_draft' => 'Password-protected posts were imported as drafts: passwords are not transferred, set a new one and publish them.',
    'export.import_unknown_visibility' => 'Posts with an unknown visibility mode were imported as private drafts: review them before publishing.',
    'export.import_price_unknown_draft' => 'The old archive has no post price or currency: posts were imported as drafts — check whether they are paid and publish them.',
    'export.import_price_invalid_draft' => 'Posts with an invalid price or currency were imported as free drafts: review them before publishing.',
];

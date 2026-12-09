<?php

/**
 * What this product is called.
 *
 * The organisation selected "Asset Library" on 9 December 2026, with
 * "SMVS Asset Library" as the organisation branding, superseding the earlier
 * Karyalay Portal / Asset Hub / Sampada names. A department is workspace
 * context beside it, not part of the name: "Multimedia - Asset Library".
 *
 * These are only the fallbacks. The live name is branding.settings.portal_name,
 * which an administrator edits in Settings -> System, and everything that shows
 * a name reads that first. They are gathered here because they used to be
 * written out in fifteen places, which is exactly how the 8 December review
 * found the login page calling itself one thing and the header another.
 *
 * The naming decision does not rename folders, assets or logical IDs, and does
 * not authorise data migration. The MCP endpoint, its X-Karyalay-Token header
 * and existing links are deliberately left alone so the private plugin keeps
 * working.
 */
return [
    // The product, across the organisation.
    'product_name' => 'Asset Library',

    // This installation, until an administrator says otherwise.
    'portal_name' => env('PORTAL_NAME', 'SMVS Asset Library'),

    'login_text' => env('PORTAL_TAGLINE', 'Secure office media and document library'),

    // For generated filenames: backups, exports, the readiness CSV.
    'slug' => 'asset-library',
];

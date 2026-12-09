<?php

namespace App\Services;

use App\Models\IntegrationConnection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Listing one folder on a connector.
 *
 * Deliberately one method. Walking a tree, capping it, deciding what counts
 * as a folder and writing the index are all the same problem whatever the
 * connector is, and they belong in ScopeIndexService; what differs between
 * Google Drive and a NAS share is only how you ask for the children of a
 * folder. Keeping that difference to one method is what lets the indexing be
 * tested without credentials - a test swaps in a client that answers from an
 * array, and everything else under test is the real code.
 *
 * @return array<int,array{remote_id:string,name:string,is_folder:bool,mime_type:?string,size:?int,web_url:?string,modified_at:?string}>
 */
interface RemoteFolderClient
{
    /** The direct children of one folder. Not recursive. */
    public function children(IntegrationConnection $connection, string $folderId): array;

    /** The name of the folder itself, for the scope record. */
    public function folderName(IntegrationConnection $connection, string $folderId): ?string;
}

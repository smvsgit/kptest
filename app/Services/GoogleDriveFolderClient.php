<?php

namespace App\Services;

use App\Models\IntegrationConnection;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Listing a Google Drive folder, and nothing else.
 *
 * The query is always "children of this folder" - never a whole-account
 * crawl, which the review named as the thing not to do. The connector's
 * stored access token is the only credential used; the portal never asks for
 * a password and never holds one.
 */
class GoogleDriveFolderClient implements RemoteFolderClient
{
    private const FIELDS = 'nextPageToken,files(id,name,mimeType,size,modifiedTime,webViewLink)';

    private const FOLDER_MIME = 'application/vnd.google-apps.folder';

    public function children(IntegrationConnection $connection, string $folderId): array
    {
        $token = $this->token($connection);
        $items = [];
        $pageToken = null;

        // Paged, because an approved folder may hold more than one page and
        // stopping at the first would quietly index part of it.
        for ($page = 0; $page < 50; $page++) {
            $response = Http::acceptJson()->withToken($token)->timeout(20)->get(
                'https://www.googleapis.com/drive/v3/files',
                array_filter([
                    'q' => "'".str_replace("'", "\\'", $folderId)."' in parents and trashed = false",
                    'fields' => self::FIELDS,
                    'pageSize' => 200,
                    'supportsAllDrives' => 'true',
                    'includeItemsFromAllDrives' => 'true',
                    'pageToken' => $pageToken,
                ]),
            );
            $response->throw();

            foreach ((array) $response->json('files', []) as $file) {
                $items[] = [
                    'remote_id' => (string) ($file['id'] ?? ''),
                    'name' => (string) ($file['name'] ?? ''),
                    'is_folder' => ($file['mimeType'] ?? '') === self::FOLDER_MIME,
                    'mime_type' => $file['mimeType'] ?? null,
                    'size' => isset($file['size']) ? (int) $file['size'] : null,
                    'web_url' => $file['webViewLink'] ?? null,
                    'modified_at' => $file['modifiedTime'] ?? null,
                ];
            }

            $pageToken = $response->json('nextPageToken');
            if (!$pageToken) break;
        }

        return $items;
    }

    public function folderName(IntegrationConnection $connection, string $folderId): ?string
    {
        try {
            $response = Http::acceptJson()->withToken($this->token($connection))->timeout(12)->get(
                'https://www.googleapis.com/drive/v3/files/'.rawurlencode($folderId),
                ['fields' => 'id,name', 'supportsAllDrives' => 'true'],
            );
            $response->throw();

            return $response->json('name');
        } catch (Throwable) {
            return null;
        }
    }

    private function token(IntegrationConnection $connection): string
    {
        $credentials = [];
        if ($connection->credentials_encrypted) {
            try {
                $credentials = json_decode(Crypt::decryptString($connection->credentials_encrypted), true) ?: [];
            } catch (Throwable) {
                $credentials = [];
            }
        }

        $token = (string) ($credentials['access_token'] ?? '');
        if ($token === '') throw new RuntimeException('This Google Drive connection has no access token.');

        return $token;
    }
}

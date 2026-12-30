### Read the cost files without uploading them by hand

GLPI can take the new files by itself from a server folder, an S3 storage (Amazon, MinIO, OVHcloud, Scaleway...)
or an Azure Blob container. The formats and the checks are those of the import by hand.

1. **Setup > Plugins > FinOps**, **Cost sources** tab, **Files read automatically** block: add a folder, an S3
   storage or an Azure container. Choose the entity that receives the costs; you need the right to import in it.
2. Click **Test**: GLPI says how many files it sees and opens the smallest one. Nothing is imported.
3. **Management > FinOps > Import**, **Read now**: the first read shows the result of each file.
4. When the result is right, turn on **costfiles** in **Setup > Automatic actions**. GLPI then reads the new
   files every hour.

**Which export to choose?** The export of a finished month. An export remade every day under a new name can hold
the same costs with revised amounts: they would be counted twice.

**Server folder.** For safety, the allowed folders are written on the server, in `config/local_define.php` of
GLPI:

```php
define('PLUGIN_FINOPS_IMPORT_DIRS', ['/srv/finops']);
```

Without this line, only `files/_plugins/finops/import` is allowed. The account of the web server only needs to
read the files. Symbolic links are not followed.

**Rights to give, and nothing more.**

| Storage | Rights | Official documentation |
|---|---|---|
| S3 | `s3:ListBucket` on the bucket, `s3:GetObject` on its files | [S3 policy examples](https://docs.aws.amazon.com/AmazonS3/latest/userguide/example-policies-s3.html) |
| Azure Blob | **Storage Blob Data Reader** role on the container | [Give access to a container](https://learn.microsoft.com/en-us/azure/storage/blobs/assign-azure-role-data-access) |
| Google Cloud Storage | S3 type, address `storage.googleapis.com`, HMAC key of a service account with the **Storage Object Viewer** role (not tested on a real account) | [HMAC keys](https://docs.cloud.google.com/storage/docs/authentication/hmackeys) |

**What the result of a file says:**

- **Refused**: the reason is written next to it. Replace the file with a corrected version, it will be read.
- **To check**: the file was replaced and lines already imported have changed. Delete the old import in the log,
  then click **Read again**.
- **Already read**: the same content exists under another name, nothing is added.

Good to know:

- A file changed less than two minutes ago waits for the next read: it may still be being copied.
- A read takes at most 50 new files; the others follow at the next read.
- A closed month never changes.
- `.csv` and `.csv.gz` files are read; Parquet is not.

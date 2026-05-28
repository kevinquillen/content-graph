# Sensitive-field redactor checklist

Per ADR 0002 §8, the sensitive-field redactor is opt-out: the
default denylist (`pass`) covers the canonical user-password case,
but anything else is up to the site builder adopting this module
to enumerate. This is a 1-pass checklist to run before enabling
content_graph in a production environment, especially before
turning on the async pipeline.

## Why this matters

Promotion packages include **every non-computed field value** from
every exported entity (subject to provider plugins' opt-out and
this redactor's denylist). On import, those values reconstitute
verbatim on the target. If a field on the source carries a secret,
that secret crosses the wire in the zip and lands on the target's
disk + database.

Drupal sites accumulate fields with secrets in surprising places:

- API integration fields (`field_api_key`, `field_oauth_token`)
- "Internal note" fields editorial teams use for unvarnished
  comments not meant for cross-environment travel
- PII fields holding birthdates, SSNs, internal IDs that shouldn't
  leave production
- Custom auth fields wrapping Auth0/Okta tokens
- Webform-style submission fields with arbitrary user input

The redactor is one place to declare these globally; everything
flowing through the package writer respects it.

## Checklist

Walk this list before enabling the async pipeline on a production
source site:

### 1. Enumerate all custom fields

```bash
drush ev '
foreach (\Drupal::service("entity_field.manager")->getFieldMap() as $type => $bundles) {
  foreach ($bundles as $name => $info) {
    if (str_starts_with($name, "field_")) {
      echo $type . "." . $name . " [" . $info["type"] . "]\n";
    }
  }
}
' | sort -u
```

Save the list. Review every entry.

### 2. Classify each field

For each field, decide one of:

- **Content** (default) — should round-trip in packages. No
  action needed. Examples: `field_title`, `field_body`,
  `field_tags`.
- **Secret** — must NOT cross the wire. Add to the denylist.
  Examples: `field_api_key`, `field_oauth_token`.
- **PII** — sensitive to redact-per-policy. Same handling as
  secrets unless your policy distinguishes them.
- **Local-only** — meaningful only in source environment.
  Examples: integration audit timestamps, "last synced with X"
  flags. Add to denylist OR remove the field entirely.

A useful heuristic for "is this a secret?":

> If a coworker reading the package zip on the staging server
> would learn something they shouldn't know, the field is
> sensitive.

### 3. Extend the denylist

Once you have the list, declare it via config:

```bash
# Override the default ['pass'] with your full denylist:
drush ev '
$denylist = [
  "pass",                  // keep the default
  "field_api_key",
  "field_oauth_token",
  "field_internal_note",
  "field_birthdate",
];
\Drupal::configFactory()
  ->getEditable("content_graph.sensitive_fields")
  ->set("denylist", $denylist)
  ->save();
'
```

(The `content_graph.sensitive_fields` config object hooks into
`SensitiveFieldRedactor`'s denylist constructor argument — see
`content_graph.services.yml` for the actual wiring you may need
to adjust depending on your config strategy.)

### 4. Verify with a round-trip dry-run

Export a single entity that uses one of your now-redacted fields,
then inspect the package zip:

```bash
drush cgxp node:UUID --output=/tmp/check.zip
unzip -p /tmp/check.zip entities/node/UUID.json | jq '.fields.field_api_key'
```

The expected output is:

```json
{
  "values": "***redacted***"
}
```

If the actual field value is in the JSON, the redactor is NOT
seeing this field. Confirm:

- The field is in the denylist exactly (case-sensitive,
  underscore-preserving)
- The config save succeeded (`drush cget
  content_graph.sensitive_fields`)
- `drush cr` was run after the config save

### 5. Document the choices

Add a `sensitive-fields.md` to your site's deployment notes
listing each redacted field and the reason. Future operators
adding fields need this to understand what to classify into the
denylist.

## Field types worth a default look

Some Drupal contrib field types' values are essentially always
sensitive when populated. If your site uses any of these, audit
their per-bundle usage explicitly:

| Field type | When sensitive | Typical adoption |
|---|---|---|
| `key:key_select` (Key module) | Always | Drupal best practice for credential storage; values are key IDs, not the secrets, but the link is sensitive |
| `webform_codemirror` with sensitive content type | Often | Custom scripts attached to webforms |
| `entity_browser_entity_reference` to a "credentials" bundle | Always | Custom auth integrations |
| Plain `text_long` storing API keys | Always (worst practice; should be moved to Key module) | Legacy integrations |

## What about the apply side?

Redaction is enforced on the **export** side: secrets never enter
the package. The apply side trusts package contents (modulo the
ADR 0002 §1 role-strip that operates on the User entity's `roles`
field unconditionally).

If a malicious operator could write a package by hand and POST it,
they could plant arbitrary content. That's the same trust model as
giving someone `apply content graph imports` permission — they
already have write access on the target. The redactor protects
against accidental leakage on legitimate exports, not malicious
inbound packages.

For malicious-inbound defenses, see ADR 0002 §1–4 (role strip,
replay protection, zip-bomb caps, path traversal).

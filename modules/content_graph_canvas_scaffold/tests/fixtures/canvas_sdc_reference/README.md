# canvas_test_sdc reference corpus

Copies of representative SDC components from
`docroot/modules/contrib/canvas/tests/modules/canvas_test_sdc/components/`
(Canvas 1.x), used by `CanvasSchemaValidatorTest` as a real-world
cross-validation corpus.

Goal: prove that `CanvasSchemaValidator`'s per-prop rules do not
false-positive on shapes that Canvas itself ships as known-good
test fixtures.

## Local modifications

- `multivalue-props.component.yml` — added `$schema:` line at top
  (upstream omits it; our validator requires it for SDC root).
  This is the only deviation from upstream.

## Components included

| File                                  | Shape coverage                          |
| ------------------------------------- | --------------------------------------- |
| `required-plain-string.component.yml` | Single required string prop             |
| `required-integer.component.yml`      | Single required integer prop            |
| `image-gallery.component.yml`         | `$ref: canvas.module/image` in array    |
| `card-with-remote-image.component.yml`| `$ref: canvas.module/image-uri` + enum  |
| `grid-container.component.yml`        | `group:`, slots, meta:enum, required    |
| `multivalue-props.component.yml`      | All multivalue prop types + meta:enum   |
| `empty-enum.component.yml`            | `enum:` with empty-string member        |

## When this drifts

If Canvas adds new prop shapes, $ref namespaces, or schema
conventions, copy the relevant `*.component.yml` from upstream and
add a row to the table above. If the validator rejects it, that's
a real signal — either the rule is too strict or Canvas's pattern
has changed.

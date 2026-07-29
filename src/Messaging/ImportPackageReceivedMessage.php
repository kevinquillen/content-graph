<?php

declare(strict_types=1);

namespace Drupal\content_graph\Messaging;

/**
 * Typed message dispatched when a package is received and queued.
 *
 * The dispatcher serializes one of these into a queue item (v1) or
 * passes it directly to a Messenger bus (future). The consumer side
 * deserializes back into this same class. Either backend gets the
 * same contract; the swap is a service-class change, not a
 * call-site change.
 *
 * Carries only the job_uuid — the consumer loads the full job row
 * from ImportJobStore. Keeping the message small avoids serialization
 * surprises and keeps queue tables sized to the count of pending
 * jobs, not the size of each package.
 */
final readonly class ImportPackageReceivedMessage {

  public function __construct(
    public string $jobUuid,
  ) {
  }

  /**
   * Serializes this message for storage in a Drupal queue item.
   *
   * The Drupal Queue API serializes the `data` payload via PHP's
   * native serialize() when the queue backend is database-backed.
   * Returning a plain array (rather than an object directly) keeps
   * the wire format stable across Drupal versions and avoids
   * accidental coupling to this class's namespace/method shape.
   *
   * @return array{schema: string, job_uuid: string}
   *   The queue payload with the schema identifier and the job UUID.
   */
  public function toQueuePayload(): array {
    return [
      'schema' => 'drupal-content-graph-import-message/v1',
      'job_uuid' => $this->jobUuid,
    ];
  }

  /**
   * Reconstructs a message from a queue item's data payload.
   *
   * @param mixed $payload
   *   The queue item's `data` field. Expected to match the shape
   *   produced by ::toQueuePayload(); malformed shapes raise.
   */
  public static function fromQueuePayload(mixed $payload): self {
    if (!is_array($payload) || !isset($payload['job_uuid']) || !is_string($payload['job_uuid'])) {
      throw new \InvalidArgumentException('Queue payload is missing or has a non-string job_uuid.');
    }
    return new self($payload['job_uuid']);
  }

}

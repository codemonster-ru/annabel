<?php

declare(strict_types=1);

namespace Codemonster\Cms\Support\Distribution\Protocol;

use stdClass;

final class LicensingSchema
{
    /** @var list<string> */
    public const ACTIONS = ['activate', 'renew', 'transfer'];

    public static function check(stdClass $document, DocumentType $type): void
    {
        $scope = ['type', 'format', 'issuerId', 'productId', 'licenseId', 'installationId', 'issuedAt', 'expiresAt'];
        if ($type === DocumentType::Request) {
            Wire::object($document, [...$scope, 'action', 'requestId', 'nonce', 'previous', 'clientKey']);
            self::scope($document);
            self::request($document);

            return;
        }

        $specific = match ($type) {
            DocumentType::Grant => ['grantSerial', 'model', 'baseTargetRef', 'rights', 'updateWindow', 'supportWindow'],
            DocumentType::Status => ['grantSerial', 'statusSequence', 'state', 'revocationScope'],
            DocumentType::ActivationResponse => ['requestDigest', 'nonce', 'action', 'grant', 'status'],
            default => throw new ProtocolError('invalid_document_type'),
        };

        Wire::object($document, [...$scope, 'epoch', 'activationId', 'activationGeneration', 'notBefore', ...$specific]);
        self::scope($document);
        Wire::integer($document->epoch);
        Wire::identity($document->activationId);
        Wire::integer($document->activationGeneration);
        $start = Wire::utc($document->notBefore);
        if ($start < Wire::utc($document->issuedAt) || $start >= Wire::utc($document->expiresAt)) {
            throw new ProtocolError('invalid_document_interval');
        }

        match ($type) {
            DocumentType::Grant => self::grant($document),
            DocumentType::Status => self::status($document),
            DocumentType::ActivationResponse => self::response($document),
        };
    }

    private static function scope(stdClass $document): void
    {
        Wire::segment($document->issuerId);
        Wire::product($document->productId);
        Wire::identity($document->licenseId);
        Wire::identity($document->installationId);
    }

    private static function request(stdClass $request): void
    {
        Wire::includes($request->action, self::ACTIONS);
        Wire::identity($request->requestId);
        Wire::identity($request->nonce);
        Wire::base64($request->clientKey, 32);

        if ($request->action === 'activate') {
            Wire::includes($request->previous, [null]);

            return;
        }

        $previous = Wire::object($request->previous, ['activationId', 'activationGeneration']);
        Wire::identity($previous->activationId);
        Wire::integer($previous->activationGeneration);
    }

    private static function grant(stdClass $grant): void
    {
        Wire::integer($grant->grantSerial);
        Wire::includes($grant->model, ['perpetual_with_updates']);
        Wire::digest($grant->baseTargetRef);

        $fields = ['download', 'install', 'activate', 'continueUse', 'updates', 'support'];
        $rights = Wire::object($grant->rights, $fields);
        foreach ($fields as $field) {
            Wire::includes($rights->$field, [true, false]);
        }
        Wire::includes($rights->continueUse, [true]);
        self::window($grant->updateWindow, $rights->updates);
        self::window($grant->supportWindow, $rights->support);
    }

    private static function status(stdClass $status): void
    {
        Wire::integer($status->grantSerial);
        Wire::integer($status->statusSequence);
        Wire::includes($status->state, ['active', 'expired', 'deactivated', 'transferred', 'revoked']);
        Wire::includes($status->revocationScope, $status->state === 'revoked' ? ['activation', 'license'] : [null]);
    }

    private static function response(stdClass $response): void
    {
        Wire::digest($response->requestDigest);
        Wire::identity($response->nonce);
        Wire::includes($response->action, self::ACTIONS);
        Wire::ref($response->grant, DocumentType::Grant->bytes());
        Wire::ref($response->status, DocumentType::Status->bytes());
    }

    private static function window(mixed $value, bool $enabled): void
    {
        if (!$enabled) {
            Wire::includes($value, [null]);

            return;
        }

        $window = Wire::object($value, ['start', 'end']);
        if (Wire::utc($window->start) >= Wire::utc($window->end)) {
            throw new ProtocolError('invalid_document_interval');
        }
    }
}

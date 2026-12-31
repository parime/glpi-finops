<?php

/**
 * -------------------------------------------------------------------------
 * FinOps plugin for GLPI
 * Copyright (C) 2026 Vincent GUILLOTTE
 * https://github.com/parime/glpi-finops
 * -------------------------------------------------------------------------
 * LICENSE
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version. See LICENSE for the full text.
 * -------------------------------------------------------------------------
 */

declare(strict_types=1);

namespace GlpiPlugin\Finops;

use CommonITILValidation;
use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Finops\Install\PurchaseTables;
use Session;
use Ticket;

/**
 * Demande d'achat d'une commande au brouillon (issue #140) : un ticket GLPI de type demande, créé sur un clic avec
 * le besoin, le montant et le budget, et validé dans GLPI par ses validations natives (onglet Validations). Une fois
 * demandée, la commande ne se valide que si le ticket est accordé, et pas au-delà du montant demandé.
 */
final class PurchaseRequest
{
    public const NONE = 'none';
    public const MISSING = 'missing';
    public const TO_ASK = 'to_ask';
    public const WAITING = 'waiting';
    public const GRANTED = 'granted';
    public const REFUSED = 'refused';

    public static function canCreate(): bool
    {
        return (bool) Session::haveRight(Ticket::$rightname, CREATE);
    }

    /**
     * État de la demande : libellé et couleur du badge.
     *
     * @return array<string, array{label: string, kind: string}>
     */
    public static function states(): array
    {
        return [
            self::NONE    => ['label' => __('No purchase request', 'finops'), 'kind' => 'neutral'],
            self::MISSING => ['label' => __('The ticket no longer exists', 'finops'), 'kind' => 'danger'],
            self::TO_ASK  => ['label' => __('Approver to choose in the ticket', 'finops'), 'kind' => 'warning'],
            self::WAITING => ['label' => __('Waiting for approval', 'finops'), 'kind' => 'warning'],
            self::GRANTED => ['label' => __('Granted', 'finops'), 'kind' => 'ok'],
            self::REFUSED => ['label' => __('Refused', 'finops'), 'kind' => 'danger'],
        ];
    }

    /**
     * @param array<string, mixed> $order
     * @return array{state: string, amount: float, ticket: array{name: string, url: string}|null}
     */
    public static function of(array $order): array
    {
        $id = (int) $order['tickets_id'];
        $amount = (float) $order['request_amount'];
        if ($id <= 0) {
            return ['state' => self::NONE, 'amount' => $amount, 'ticket' => null];
        }
        $ticket = new Ticket();
        if (!$ticket->getFromDB($id) || $ticket->fields['is_deleted']) {
            return ['state' => self::MISSING, 'amount' => $amount, 'ticket' => null];
        }

        return [
            'state' => match ((int) $ticket->fields['global_validation']) {
                CommonITILValidation::ACCEPTED => self::GRANTED,
                CommonITILValidation::REFUSED  => self::REFUSED,
                CommonITILValidation::WAITING  => self::WAITING,
                default                        => self::TO_ASK,
            },
            'amount' => $amount,
            'ticket' => LinkedItem::present($ticket),
        ];
    }

    /**
     * Refuse la validation d'une commande dont la demande n'est pas accordée pour ce montant.
     *
     * @param array<string, mixed> $order
     * @throws PurchaseException
     */
    public static function requireApproval(array $order, float $amount): void
    {
        $request = self::of($order);
        if ($request['state'] === self::NONE) {
            if (Config::load()['purchase_request'] === '1') {
                throw new PurchaseException(
                    __('A granted purchase request is needed before approving an order: create it first.', 'finops')
                );
            }

            return;
        }
        if ($request['state'] !== self::GRANTED) {
            throw new PurchaseException(sprintf(
                __('The purchase request is not granted yet (%s).', 'finops'),
                self::states()[$request['state']]['label']
            ));
        }
        if (PurchaseMath::above($amount, $request['amount'])) {
            throw new PurchaseException(sprintf(
                __('The order is above the amount that was granted (%s): create a new purchase request.', 'finops'),
                number_format($request['amount'], 2, '.', ' ') . ' ' . $order['currency']
            ));
        }
    }

    /**
     * Une nouvelle demande a un sens : aucune, disparue, refusée, ou montant augmenté depuis.
     *
     * @param array{state: string, amount: float} $request
     */
    public static function canAsk(array $request, float $amount): bool
    {
        return in_array($request['state'], [self::NONE, self::MISSING, self::REFUSED], true)
            || PurchaseMath::above($amount, $request['amount']);
    }

    /**
     * Crée le ticket de la demande et le relie à la commande. L'appelant a vérifié le droit UPDATE sur la commande.
     *
     * @return int Identifiant du ticket.
     * @throws PurchaseException
     */
    public static function create(PurchaseOrder $order): int
    {
        global $CFG_GLPI, $DB;

        if (!self::canCreate()) {
            throw new PurchaseException(__('Your profile cannot create a ticket in GLPI.', 'finops'));
        }

        return $order->exclusively(static function () use ($order, $CFG_GLPI, $DB): int {
            $order->requireState(PurchaseMath::DRAFT);
            $summary = PurchaseReport::summary($order->fields);
            if ($summary['lines'] === 0) {
                throw new PurchaseException(__('Add at least one line before asking for approval.', 'finops'));
            }
            if (!self::canAsk(self::of($order->fields), $summary['amount'])) {
                throw new PurchaseException(__('A purchase request already exists for this order.', 'finops'));
            }
            $id = $order->getID();
            $requester = (int) $order->fields['users_id'] ?: (int) Session::getLoginUserID();
            $ticket = (int) (new Ticket())->add([
                'name'        => mb_substr(
                    sprintf(__('Purchase request: %s', 'finops'), $order->fields['name']),
                    0,
                    255
                ),
                'content'     => TemplateRenderer::getInstance()->render('@finops/ticket_purchase.html.twig', [
                    'order'  => $order->fields,
                    'totals' => $summary['totals'],
                    'lines'  => PurchaseReport::lines(
                        PurchaseReport::children(PurchaseTables::LINES, [$id])[$id] ?? [],
                        []
                    ),
                    'budget' => PurchaseBudget::ofOrder($order->fields)['name'] ?? '',
                    'url'    => (string) $CFG_GLPI['url_base'] . Menu::url('purchaseorder.form', ['id' => $id], false),
                ]),
                'type'        => Ticket::DEMAND_TYPE,
                'entities_id' => (int) $order->fields['entities_id'],
                '_users_id_requester' => $requester,
            ]);
            if ($ticket <= 0) {
                throw new PurchaseException(__('The ticket could not be created.', 'finops'));
            }
            $DB->update(PurchaseTables::ORDERS, [
                'tickets_id' => $ticket, 'request_amount' => $summary['amount'],
            ], ['id' => $id]);
            $order->note(sprintf(__('Purchase request: ticket %d', 'finops'), $ticket));

            return $ticket;
        });
    }
}

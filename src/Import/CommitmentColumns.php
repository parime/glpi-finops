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

namespace GlpiPlugin\Finops\Import;

/**
 * Engagements (réservations, plans d'économies) lus dans les colonnes d'un export déjà reconnu (issue #20).
 * Seules des colonnes documentées par l'éditeur sont lues ; une valeur absente est dite absente (c_gap),
 * jamais remplacée par zéro.
 *
 * Utilisation (part de l'engagement payé qui a servi), en montants amortis :
 * - FOCUS : EffectiveCost des lignes Usage, selon CommitmentDiscountStatus (Used ou Unused).
 *   https://github.com/FinOps-Open-Cost-and-Usage-Spec/FOCUS_Spec/tree/v1.0/specification/columns
 * - AWS, instances réservées : ligne RIFee. Payé = lineItem/UnblendedCost (part récurrente) +
 *   reservation/AmortizedUpfrontFeeForBillingPeriod ; inutilisé = reservation/UnusedRecurringFee +
 *   reservation/UnusedAmortizedUpfrontFeeForBillingPeriod. AWS ne donne pas ces colonnes pour tous les services.
 *   https://docs.aws.amazon.com/cur/latest/userguide/reservation-columns.html
 *   https://docs.aws.amazon.com/cur/latest/userguide/table-dictionary-cur2-reservation.html
 * - AWS, Savings Plans : ligne SavingsPlanRecurringFee, savingsPlan/UsedCommitment et
 *   savingsPlan/TotalCommitmentToDate.
 *   https://docs.aws.amazon.com/cur/latest/userguide/savingsplans-columns.html
 *   https://docs.aws.amazon.com/cur/latest/userguide/table-dictionary-cur2-savings-plan.html
 * - Azure : coût des lignes Usage et UnusedReservation ou UnusedSavingsPlan, dans l'export amorti seulement ;
 *   dans l'export réel, l'usage couvert vaut zéro et l'inutilisé n'existe pas.
 *   https://learn.microsoft.com/en-us/azure/cost-management-billing/reservations/understand-reserved-instance-usage-ea
 *   https://learn.microsoft.com/en-us/azure/cost-management-billing/savings-plan/utilization-cost-reports
 *
 * Couverture (part de la consommation passée par un engagement), au prix public à la demande, seule base
 * commune aux lignes couvertes et non couvertes : ListCost (FOCUS), pricing/publicOnDemandCost (AWS,
 * https://docs.aws.amazon.com/cur/latest/userguide/pricing-columns.html), paygCostInBillingCurrency ou, en
 * contrat Enterprise, PayGPrice × Quantity (Azure,
 * https://learn.microsoft.com/en-us/azure/cost-management-billing/automate/understand-usage-details-fields).
 *
 * Échéance : reservation/EndTime et savingsPlan/EndTime (AWS). Ni FOCUS 1.0 à 1.2 ni Azure n'en ont une.
 */
final class CommitmentColumns
{
    /** Colonne lue => noms, forme historique puis CUR 2.0. */
    private const AWS = [
        'type'         => ['lineItem/LineItemType', 'line_item_line_item_type'],
        'fee'          => ['lineItem/UnblendedCost', 'line_item_unblended_cost'],
        'ri'           => ['reservation/ReservationARN', 'reservation_reservation_a_r_n'],
        'ri_begin'     => ['reservation/StartTime', 'reservation_start_time'],
        'ri_end'       => ['reservation/EndTime', 'reservation_end_time'],
        'ri_upfront'   => [
            'reservation/AmortizedUpfrontFeeForBillingPeriod',
            'reservation_amortized_upfront_fee_for_billing_period',
        ],
        'ri_unused_upfront' => [
            'reservation/UnusedAmortizedUpfrontFeeForBillingPeriod',
            'reservation_unused_amortized_upfront_fee_for_billing_period',
        ],
        'ri_unused_fee' => ['reservation/UnusedRecurringFee', 'reservation_unused_recurring_fee'],
        // La documentation écrit SavingsPlanArn (titre) et SavingsPlanARN (ancre).
        'sp'           => [
            'savingsPlan/SavingsPlanARN', 'savingsPlan/SavingsPlanArn', 'savings_plan_savings_plan_a_r_n',
        ],
        'sp_type'      => ['savingsPlan/OfferingType', 'savings_plan_offering_type'],
        'sp_begin'     => ['savingsPlan/StartTime', 'savings_plan_start_time'],
        'sp_end'       => ['savingsPlan/EndTime', 'savings_plan_end_time'],
        'sp_total'     => ['savingsPlan/TotalCommitmentToDate', 'savings_plan_total_commitment_to_date'],
        'sp_used'      => ['savingsPlan/UsedCommitment', 'savings_plan_used_commitment'],
        'list'         => ['pricing/publicOnDemandCost', 'pricing_public_on_demand_cost'],
    ];

    private const FOCUS = [
        'category' => ['ChargeCategory'],
        'id'       => ['CommitmentDiscountId'],
        'name'     => ['CommitmentDiscountName'],
        'kind'     => ['CommitmentDiscountType'],
        'status'   => ['CommitmentDiscountStatus'],
        'cost'     => ['EffectiveCost'],
        'list'     => ['ListCost'],
    ];

    /** Noms Azure normalisés (AzureCostFormat). */
    private const AZURE = [
        'charge'      => ['chargetype'],
        'model'       => ['pricingmodel'],
        'reservation' => ['reservationid'],
        'reservation_name' => ['reservationname'],
        'benefit'     => ['benefitid'],
        'benefit_name' => ['benefitname'],
        'term'        => ['term'],
        'cost'        => ['costinbillingcurrency'],
        'payg_cost'   => ['paygcostinbillingcurrency'],
        'payg_price'  => ['paygprice'],
        'quantity'    => ['quantity'],
        // Colonne propre au contrat MCA : le prix n'y est pas forcément dans la devise de facturation.
        'pricing_currency' => ['pricingcurrency'],
    ];

    /** @var array<string, int> */
    private readonly array $positions;

    /**
     * @param list<string|null> $header
     * @param string $variant Export Azure : AzureCostFormat::VARIANT_*, vide si le fichier ne le dit pas.
     */
    public function __construct(
        private readonly string $format,
        array $header,
        private readonly string $variant = ''
    ) {
        $columns = match ($format) {
            CsvCostParser::FORMAT_FOCUS   => self::FOCUS,
            CsvCostParser::FORMAT_AWS_CUR => self::AWS,
            CsvCostParser::FORMAT_AZURE   => self::AZURE,
            default                       => [],
        };
        $names = [];
        foreach ($header as $position => $name) {
            $name = $format === CsvCostParser::FORMAT_AZURE
                ? strtolower((string) preg_replace('/\s+/', '', (string) $name))
                : trim((string) $name);
            $names[$name] ??= $position;
        }
        $positions = [];
        foreach ($columns as $column => $aliases) {
            foreach ($aliases as $alias) {
                if (isset($names[$alias])) {
                    $positions[$column] = $names[$alias];
                    break;
                }
            }
        }
        $this->positions = $positions;
    }

    /**
     * Ce qu'une ligne dit des engagements ; vide si elle n'en dit rien. Clés rendues, toutes en texte :
     * - c_commitment (« 1 » : ligne d'un engagement), c_id, c_name, c_type, c_begin, c_end ;
     * - c_used et c_unused, ou c_gap (« 1 » : l'export ne permet pas de les connaître) ;
     * - c_usage (« 1 » : consommation), c_list (vide : prix public absent), c_covered (« 1 » : couverte).
     *
     * @param list<string|null> $cells
     * @return array<string, string>
     */
    public function read(array $cells): array
    {
        return match ($this->format) {
            CsvCostParser::FORMAT_FOCUS   => $this->focus($cells),
            CsvCostParser::FORMAT_AWS_CUR => $this->aws($cells),
            CsvCostParser::FORMAT_AZURE   => $this->azure($cells),
            default                       => [],
        };
    }

    /**
     * @param list<string|null> $cells
     * @return array<string, string>
     */
    private function focus(array $cells): array
    {
        if ($this->text($cells, 'category') !== 'Usage') {
            return [];
        }
        $status = $this->text($cells, 'status');
        $id = $this->text($cells, 'id');
        $row = $status === 'Unused' ? [] : $this->usage($this->amount($cells, 'list'), $status === 'Used');
        if ($id === '' && $status === '') {
            return $row;
        }
        $cost = $this->amount($cells, 'cost');

        return $row + self::commitment(
            $id,
            $this->text($cells, 'name'),
            $this->text($cells, 'kind')
        ) + match ($status) {
            'Used'   => self::utilization($cost, 0.0),
            'Unused' => self::utilization(0.0, $cost),
            default  => self::utilization(null, null),
        };
    }

    /**
     * @param list<string|null> $cells
     * @return array<string, string>
     */
    private function aws(array $cells): array
    {
        $type = $this->text($cells, 'type');
        if ($type === 'RIFee') {
            $paid = self::sum($this->amount($cells, 'fee'), $this->amount($cells, 'ri_upfront'));
            $unused = self::sum($this->amount($cells, 'ri_unused_fee'), $this->amount($cells, 'ri_unused_upfront'));

            return self::commitment(
                $this->text($cells, 'ri'),
                '',
                'Reserved Instance',
                $this->text($cells, 'ri_begin'),
                $this->text($cells, 'ri_end')
            ) + self::paid($paid, $unused);
        }
        if ($type === 'SavingsPlanRecurringFee') {
            $total = $this->amount($cells, 'sp_total');
            $used = $this->amount($cells, 'sp_used');

            return self::commitment(
                $this->text($cells, 'sp'),
                '',
                $this->text($cells, 'sp_type') ?: 'Savings Plan',
                $this->text($cells, 'sp_begin'),
                $this->text($cells, 'sp_end')
            ) + self::paid($total, $total === null || $used === null ? null : $total - $used);
        }

        return match ($type) {
            'Usage'                                      => $this->usage($this->amount($cells, 'list'), false),
            'DiscountedUsage', 'SavingsPlanCoveredUsage' => $this->usage($this->amount($cells, 'list'), true),
            default                                      => [],
        };
    }

    /**
     * @param list<string|null> $cells
     * @return array<string, string>
     */
    private function azure(array $cells): array
    {
        $charge = strtolower($this->text($cells, 'charge'));
        $model = $this->text($cells, 'model');
        $unused = in_array($charge, AzureCostFormat::AMORTIZED_CHARGE_TYPES, true);
        if (!$unused && $charge !== 'usage') {
            return [];
        }
        $committed = $unused || in_array(strtolower($model), AzureCostFormat::COMMITMENT_PRICING_MODELS, true);
        // Un Flex Plan couvre aussi de la consommation, mais son inutilisé n'est pas documenté.
        $row = $unused ? [] : $this->usage($this->azureList($cells, $model), $committed || $model === 'FlexPlan');
        if (!$committed) {
            return $row;
        }
        $kind = $charge === 'unusedreservation' || strtolower($model) === 'reservation' ? 'reservation' : 'benefit';
        $cost = $this->amount($cells, 'cost');
        $amortized = $this->variant === AzureCostFormat::VARIANT_AMORTIZED;

        return $row + self::commitment(
            $this->text($cells, $kind),
            $this->text($cells, $kind . '_name'),
            trim(($kind === 'reservation' ? 'Reservation ' : 'SavingsPlan ') . $this->text($cells, 'term'))
        ) + match (true) {
            $unused    => self::utilization(0.0, $cost),
            $amortized => self::utilization($cost, 0.0),
            default    => self::utilization(null, null),
        };
    }

    /**
     * Consommation Azure au prix public, dans la devise de facturation ; null si l'export ne la donne pas.
     *
     * @param list<string|null> $cells
     */
    private function azureList(array $cells, string $model): ?float
    {
        if (isset($this->positions['payg_cost'])) {
            return $this->amount($cells, 'payg_cost');
        }
        // En contrat Enterprise, prix et facture sont dans la même devise, sauf pour le modèle Spot.
        if (isset($this->positions['pricing_currency']) || in_array($model, ['Spot', 'SpotPlus'], true)) {
            return null;
        }
        $price = $this->amount($cells, 'payg_price');
        $quantity = $this->amount($cells, 'quantity');

        return $price === null || $quantity === null ? null : $price * $quantity;
    }

    /**
     * @return array<string, string>
     */
    private static function commitment(
        string $id,
        string $name,
        string $type,
        string $begin = '',
        string $end = ''
    ): array {
        return [
            'c_commitment' => '1',
            'c_id'         => $id,
            'c_name'       => $name,
            'c_type'       => mb_substr($type, 0, 100),
            'c_begin'      => CsvCostParser::parseDate($begin) ?? '',
            'c_end'        => CsvCostParser::parseDate($end) ?? '',
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function paid(?float $total, ?float $unused): array
    {
        return self::utilization($total === null || $unused === null ? null : $total - $unused, $unused);
    }

    /**
     * @return array<string, string>
     */
    private static function utilization(?float $used, ?float $unused): array
    {
        return $used === null || $unused === null
            ? ['c_gap' => '1']
            : ['c_used' => self::decimal($used), 'c_unused' => self::decimal($unused)];
    }

    /**
     * @return array<string, string>
     */
    private function usage(?float $list, bool $covered): array
    {
        return [
            'c_usage'   => '1',
            'c_list'    => $list === null ? '' : self::decimal($list),
            'c_covered' => $covered ? '1' : '',
        ];
    }

    private static function sum(?float $a, ?float $b): ?float
    {
        return $a === null || $b === null ? null : $a + $b;
    }

    private static function decimal(float $value): string
    {
        return number_format($value, 6, '.', '');
    }

    /**
     * @param list<string|null> $cells
     */
    private function text(array $cells, string $column): string
    {
        $value = CsvCostParser::clean((string) ($cells[$this->positions[$column] ?? -1] ?? ''));

        return $this->format === CsvCostParser::FORMAT_FOCUS ? FocusFormat::value($value) : $value;
    }

    /**
     * @param list<string|null> $cells
     */
    private function amount(array $cells, string $column): ?float
    {
        $value = $this->text($cells, $column);
        $amount = $value === '' ? null : CsvCostParser::parseAmount(FocusFormat::amount($value));

        return $amount === null ? null : (float) $amount;
    }
}

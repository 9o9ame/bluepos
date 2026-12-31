<?php

namespace App\Http\Requests\Sales;

class AmendSaleRequest extends StoreSaleRequest
{
    /**
     * @return array<string,mixed>
     */
    public function rules(): array
    {
        $rules = parent::rules();

        unset(
            $rules['sale_date'],
            $rules['due_date'],
            $rules['customer_ulid'],
            $rules['customer_name'],
            $rules['customer_phone'],
            $rules['salesman_ulid'],
            $rules['payment_due'],
            $rules['initial_payment'],
            $rules['initial_payment.amount'],
            $rules['initial_payment.method'],
            $rules['initial_payment.reference'],
            $rules['initial_payment.account_ulid'],
            $rules['initial_payments'],
            $rules['initial_payments.*.amount'],
            $rules['initial_payments.*.method'],
            $rules['initial_payments.*.reference'],
            $rules['initial_payments.*.account_ulid'],
            $rules['warehouse_ulid'],
            $rules['items.*.lot_selection'], $rules['items.*.lot_fefo_confirmed'],
            $rules['items.*.lot_selection.*.lot_ulid'], $rules['items.*.lot_selection.*.quantity'],
        );

        $rules['lot_revision_inputs'] = ['sometimes','array','max:500'];
        $rules['lot_revision_inputs.*'] = ['array:product_ulid,lot_inputs'];
        $rules['lot_revision_inputs.*.product_ulid'] = ['required','string','size:26','distinct'];
        $rules = [...$rules,...\App\Http\Requests\Inventory\InventoryLotInputRules::rules(false,'lot_revision_inputs.*.')];
        $rules['revision_reason'] = ['required', 'string', 'max:500'];

        return $rules;
    }
}

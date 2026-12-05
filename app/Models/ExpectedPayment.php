<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
class ExpectedPayment extends Model {
    protected $guarded=['id'];
    protected $casts=['amount'=>'decimal:2','expected_date'=>'date','checked_at'=>'datetime'];
    public function transaction(){return $this->belongsTo(BankTransaction::class,'bank_transaction_id');}
    public function cashFlowLines(){return $this->hasMany(\App\Modules\JobCashFlow\Models\CashFlowLine::class,'expected_payment_id');}
}

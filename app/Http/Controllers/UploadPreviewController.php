<?php
namespace App\Http\Controllers;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
class UploadPreviewController extends Controller {
    public function show(){return view('operations.preview');}
    public function inspect(Request $request){
        $request->validate(['file'=>'required|file|max:51200','bank_type'=>'required|in:ICICI,SBI']);
        $path=$request->file('file')->getRealPath();$head=file_get_contents($path,false,null,0,8192);$rows=[];$headers=[];$warnings=[];$format='';
        try {
            if($request->bank_type==='SBI') {
                $format='SBI tilde-delimited response';$headers=['Serial','Corporate ID','Customer','Type','Amount','Debit account','IFSC','Beneficiary account','Beneficiary','Client remarks','Beneficiary remarks','Transaction ID','Transaction date','Invoice','Advice','Email','Mobile','Payment date','Status','UTR'];
                $handle=fopen($path,'r');while(count($rows)<10 && ($row=fgetcsv($handle,0,'~'))!==false){if($row===[null])continue;if(stripos($row[0]??'','Sl. No')!==false)continue;if(count($row)<19)$warnings[]='A sampled row has fewer than 19 fields.';if(!is_numeric(str_replace(',','',$row[4]??'')) || (float)str_replace(',','',$row[4]??'')<=0)$warnings[]='A sampled amount is missing, invalid or non-positive.';if(empty($row[19]))$warnings[]='A sampled row has no payment UTR.';$rows[]=array_slice($row,0,20);}fclose($handle);
            } else {
                $raw=[];
                if(str_starts_with($head,"PK\x03\x04")||str_starts_with($head,"\xD0\xCF\x11\xE0")){
                    $format='Excel workbook';$reader=\PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path);$reader->setReadDataOnly(true);$reader->setReadFilter(new class implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {public function readCell($columnAddress,$row,$worksheetName=''){return $row<=20;}});$book=$reader->load($path);$raw=$book->getActiveSheet()->toArray();$book->disconnectWorksheets();
                }elseif(stripos($head,'<table')!==false || stripos($head,'<html')!==false){
                    $format='HTML report';$dom=new \DOMDocument();$previous=libxml_use_internal_errors(true);$dom->loadHTML(file_get_contents($path),LIBXML_NONET);libxml_clear_errors();libxml_use_internal_errors($previous);foreach($dom->getElementsByTagName('tr') as $tr){$values=[];foreach($tr->childNodes as $cell)if(in_array(strtolower($cell->nodeName),['td','th']))$values[]=trim($cell->textContent);$raw[]=$values;if(count($raw)>=20)break;}
                }else{$format='Delimited text report';$delimiter=substr_count($head,"\t")>substr_count($head,',')?"\t":',';$handle=fopen($path,'r');while(count($raw)<20 && ($row=fgetcsv($handle,0,$delimiter))!==false)$raw[]=$row;fclose($handle);}
                foreach($raw as $row){if(!$headers){$keys=array_map(fn($v)=>trim(preg_replace('/[^a-z0-9]+/','_',strtolower((string)$v)),'_'),$row);if(in_array('status',$keys) && (in_array('amount',$keys)||in_array('data_string',$keys)))$headers=$row;continue;}if(array_filter($row))$rows[]=$row;if(count($rows)>=10)break;}
                if(!$headers)$warnings[]='No supported ICICI header found in the first 20 rows.';
                if(str_contains(strtolower(implode(' ',$headers)),'data_string')){$format.=' — packed ICICI response';$warnings[]='Packed response: confirm the bank specification for the inner pipe-delimited reference fields.';}
            }
            if(!$rows)$warnings[]='No sample transaction rows found.';
        }catch(\Throwable $e){throw ValidationException::withMessages(['file'=>'Preview failed: '.$e->getMessage()]);}
        $warnings=array_unique($warnings);
        return view('operations.preview',compact('headers','rows','warnings','format'));
    }
}

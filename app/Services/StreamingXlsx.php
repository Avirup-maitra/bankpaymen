<?php
namespace App\Services;
use ZipArchive;
class StreamingXlsx {
    private static function writeAll($handle,string $text): void {
        $length=strlen($text);$offset=0;
        while($offset<$length){$written=fwrite($handle,substr($text,$offset));if($written===false||$written===0)throw new \RuntimeException('Export disk write failed.');$offset+=$written;}
    }
    public function write(string $path, array $headers, iterable $rows): int {
        $xml = tempnam(dirname($path),'sheet-'); $handle = fopen($xml,'wb'); $count = 0;
        $write = function(array $row, int $number) use ($handle) {
            $line = '<row r="'.$number.'">';
            foreach(array_values($row) as $i=>$value) {
                $col='';$n=$i+1;while($n){$n--;$col=chr(65+$n%26).$col;$n=intdiv($n,26);}
                if (is_array($value) && isset($value['number'])) { if (!preg_match('/^-?\d+(\.\d+)?$/D',$value['number'])) throw new \RuntimeException('Invalid numeric export cell.'); $line .= '<c r="'.$col.$number.'" t="n"><v>'.$value['number'].'</v></c>'; continue; }
                $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',(string)$value);
                $line .= '<c r="'.$col.$number.'" t="inlineStr"><is><t xml:space="preserve">'.htmlspecialchars($value,ENT_XML1|ENT_QUOTES,'UTF-8').'</t></is></c>';
            }
            self::writeAll($handle,$line.'</row>');
        };
        try {
            self::writeAll($handle,'<?xml version="1.0" encoding="UTF-8"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>');
            $write($headers,1);
            foreach($rows as $row) { if (++$count > 1048575) throw new \RuntimeException('Excel row limit exceeded. Export a smaller date range as CSV.'); $write($row,$count+1); }
            self::writeAll($handle,'</sheetData></worksheet>');fclose($handle);$handle=null;
            $zip=new ZipArchive(); if($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)!==true) throw new \RuntimeException('Cannot create export archive.');
            $zip->addFromString('[Content_Types].xml','<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>');
            $zip->addFromString('_rels/.rels','<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>');
            $zip->addFromString('xl/workbook.xml','<?xml version="1.0"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Payments" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels','<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/></Relationships>');
            $zip->addFile($xml,'xl/worksheets/sheet1.xml');if(!$zip->close()) throw new \RuntimeException('Export archive could not be finalized.');
            return $count;
        } finally { if(is_resource($handle)) fclose($handle); if(is_file($xml)) unlink($xml); }
    }
}

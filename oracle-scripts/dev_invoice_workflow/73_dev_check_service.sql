-- APPS@DEV only. TOAD F9 once, dedicated clean session. DDL commits implicitly.
-- Back up the current procedure with 61 first. Installer service dev. Concurrent CHECK service ebs_DEV (request 28310100).
declare
  approved_change constant varchar2(40) := :confirm_update;
  n number;
begin
  if nvl(approved_change,'?') <> 'DEV_SERVICE_1361' then
    raise_application_error(-20160,'Disabled until DBA review and backup');
  end if;
  select count(*) into n from dual where sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
 and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141';
  if n<>1 then raise_application_error(-20161,'Unexpected DEV target or edition'); end if;
  select count(*) into n from user_dependencies where referenced_name='XXBNR_DEV_AP_CHECK'
    and referenced_owner='APPS' and referenced_type='PROCEDURE';
  if n<>0 then raise_application_error(-20162,'Review dependent objects before replacement'); end if;
  select count(*) into n from apps.fnd_application where application_id=20003 and application_short_name='XXBNR';
  if n<>1 then raise_application_error(-20163,'Unexpected custom application'); end if;
 select count(*) into n from apps.fnd_user u
 join apps.fnd_user_resp_groups_direct d on d.user_id=u.user_id
 join apps.fnd_responsibility r on r.application_id=d.responsibility_application_id
  and r.responsibility_id=d.responsibility_id
 where u.user_name='B'||chr(38)||'R-USER6A' and u.user_id=1361
  and r.application_id=200 and r.responsibility_id=50272
  and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date '4712-12-31')
  and trunc(sysdate) between trunc(d.start_date) and nvl(trunc(d.end_date),date '4712-12-31')
  and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date '4712-12-31');
 if n<>1 then raise_application_error(-20112,'Expected one active tester assignment. Review 53.'); end if;
with expected as (
 select 1 seq_no,184 file_line,'77960C23BF01F83AD9C812BFB674F9F04CA541119323FD576C8C02C4A87FA2A1' digest from dual
 union all select 2 seq_no,185 file_line,'6C7E8190A7604619446AB362D3C16598C3ABC5FFC56CA98AA07BDF88F159010D' digest from dual
 union all select 3 seq_no,186 file_line,'31387DE535D1417C813F6177BCF8455639513F353C300885F3904CAAD471222A' digest from dual
 union all select 4 seq_no,187 file_line,'A0A52BE6B2753C47B7B769242501B1ECCEF48013152086307C30FD1D39FDCFE4' digest from dual
 union all select 5 seq_no,188 file_line,'A145419050B88888B2142F18096CB18626F09FA8A384993CF17CB5F0934E2D6C' digest from dual
 union all select 6 seq_no,189 file_line,'FECC945CAECE86D5744EE0A509F902E05B20096032C922ACAD7E859FBB3222C1' digest from dual
 union all select 7 seq_no,190 file_line,'49429391FE4D4747B7764A4A91C9FBB04A3521993FD40ED2CBC08431A4500BE0' digest from dual
 union all select 8 seq_no,191 file_line,'8462ED41502E89612D1688B2CFCAC74F845696D4CF6F62C848357E0FD6FC977C' digest from dual
 union all select 9 seq_no,192 file_line,'339F9783F86EA9D4CD02E50758B47BF6B2BDCF7DCD1EACA8C011A06B493AD105' digest from dual
 union all select 10 seq_no,193 file_line,'7BC24D2AF41CF3D9258FDAFC54F36984A90EA1ABFB4EF08BC544FB642FF89141' digest from dual
 union all select 11 seq_no,194 file_line,'D992B49D73013495822FB7ED2D13D598CA5E90CF9B2CC434B468176DE1BC892B' digest from dual
 union all select 12 seq_no,196 file_line,'FD991293D632CEA96DDDCE4FA40081AC4A16451D01E0C738071E66857FAAD858' digest from dual
 union all select 13 seq_no,197 file_line,'188837F9D5FEFA21EB24F3D748CF6BA8D387A7787267FD69199FA6E55E1D0E42' digest from dual
 union all select 14 seq_no,198 file_line,'E6F07D43B5C21DB0FBB9A31FEAC2DC599787763393DD5ACBFAD80E247EB02AD5' digest from dual
 union all select 15 seq_no,199 file_line,'3B72772E51098048BBDAC40ED9C33A376A171196A90EFCB3FD8392719A94600C' digest from dual
 union all select 16 seq_no,200 file_line,'880AD17C5872B70A3050EB7D1B35F2DBF9301F3B573E978A48854BD044886887' digest from dual
 union all select 17 seq_no,201 file_line,'85DDCA182E456D1C21FBF165516DF7A2F119DE37CF439E2705CB786B054E1D46' digest from dual
 union all select 18 seq_no,202 file_line,'A184D0C329FC672F395DD366D518A0B6B74322AC8906FD41F4444E89A667DFDB' digest from dual
 union all select 19 seq_no,203 file_line,'3F9246B993E7AFC775E28E13DB0C0A2F053733D6C4A5756C2D906EAA65EC9206' digest from dual
 union all select 20 seq_no,204 file_line,'B2B685D7DCCE463658513A44D13DE5008265782B0317A79D60DD7A72C8D98436' digest from dual
 union all select 21 seq_no,205 file_line,'F08769272E5ABB50FFAB0C7BD45E172CDBA852D21A76EB73F80A8C53DCA35F08' digest from dual
 union all select 22 seq_no,206 file_line,'E15EB3A81C4EA3BC8CDEC410BE84746C7E03B0BD013DD8A43D90054EC686AFEA' digest from dual
 union all select 23 seq_no,207 file_line,'F08769272E5ABB50FFAB0C7BD45E172CDBA852D21A76EB73F80A8C53DCA35F08' digest from dual
 union all select 24 seq_no,208 file_line,'75AE5433785B94D759D3D16DF44295E2A8D599660C1EBC73FDF83CD3F969DC72' digest from dual
 union all select 25 seq_no,209 file_line,'F08769272E5ABB50FFAB0C7BD45E172CDBA852D21A76EB73F80A8C53DCA35F08' digest from dual
 union all select 26 seq_no,210 file_line,'C26A2E024560D6F0254578BB818FED73430997E698FD74C6187D98B1AFF62D47' digest from dual
 union all select 27 seq_no,211 file_line,'411312369000A071E80B646ED448042D06CE5C39B81B62540983EBE47BEF0426' digest from dual
 union all select 28 seq_no,212 file_line,'34884E6A49887F0E12B510445CDD45D1097FB1B3C2EC1FD02BD2113986199607' digest from dual
 union all select 29 seq_no,213 file_line,'CEE7D310AA6D9AEA27415C5520F011E3939880534195C18B53D09828AD667AC3' digest from dual
 union all select 30 seq_no,214 file_line,'4481EA455BFB6F9EE911F467EFE1A1AC0D95320851F6DA5B35570E9760FD1E9A' digest from dual
 union all select 31 seq_no,215 file_line,'77807F9BD111C253460326F03360FEF69EE93892B6DA869DC5B2343745674367' digest from dual
 union all select 32 seq_no,216 file_line,'9C870537F3D04FD050942A7AF11A13839AA6CF572E9E2BF3110B0625F7B27BB4' digest from dual
 union all select 33 seq_no,217 file_line,'A6DA3E7655601386407BF15D9755A2BD8B5844E169D8C45A07B7F1C4AD73D22A' digest from dual
 union all select 34 seq_no,218 file_line,'76AB04A7E2FE286900E15109BDC9ECA9F0844B5BE15B6F6EE233542D20695683' digest from dual
 union all select 35 seq_no,219 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 36 seq_no,220 file_line,'F92FBD43BF1043886D78DF588B0F5A99D676C9157741B5FAF2B9F1A46A73B863' digest from dual
 union all select 37 seq_no,221 file_line,'2E0B88B0ECBE08CB63DDC6FE82CFC1F3FBDA7B1B1629BF1198BA607EDCB070EF' digest from dual
 union all select 38 seq_no,222 file_line,'D0521C1ABC951059A1F12DAE1E6E8152A8CE8D4C465B2C3313070A8160058FF4' digest from dual
 union all select 39 seq_no,223 file_line,'FA978B6BE7E2A749ABCCB9914BE24E3776FEA9B236E023C993651C40C7CEF0EE' digest from dual
 union all select 40 seq_no,224 file_line,'7C60AE236D49C328053C95472B2124E0A1E05526767117C4A128AD495D533CA8' digest from dual
 union all select 41 seq_no,225 file_line,'2FA4687C25B18CA347C1C99CE338E4260C5BC6F04A65AA2FB75E2FFFE0EDF107' digest from dual
 union all select 42 seq_no,226 file_line,'37DF1F04CF4D0AE1591DA2D16409F711A202DA84EA7A6CE976E067B21753A375' digest from dual
 union all select 43 seq_no,227 file_line,'F4C204FD44101CF2CCD9D2C6E8491F983989BCD1CBF57A47E716302480A6FAA3' digest from dual
 union all select 44 seq_no,228 file_line,'D76B0AB22E48FE10F0A15666E65B07355172058640F27CB3E200606E69ACB5FA' digest from dual
 union all select 45 seq_no,229 file_line,'FFACFCA661976C4D54A4DFEFACD9E1A6ACE54E2AD5DA0AD01AEEAF48ED2E3300' digest from dual
 union all select 46 seq_no,230 file_line,'7C30040642C01451AED3C33058D2677E03850C55BB7A9B2215F2ED89E630673B' digest from dual
 union all select 47 seq_no,231 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 48 seq_no,232 file_line,'73DE080C1BF6DB3C50A814F59EDC498099D9A18C5C4432F5C8804E2004F1BF3A' digest from dual
 union all select 49 seq_no,233 file_line,'D82A637F59D02AD4C588FE9B00B0D86EFC6C6539FF9034991C2931C06996D32F' digest from dual
 union all select 50 seq_no,234 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 51 seq_no,236 file_line,'24AA49BABCF6B6BEDB6CD54E36460D37022D35E9541FF91D187F57DBAFC28FBA' digest from dual
 union all select 52 seq_no,237 file_line,'D6FE2C8E563E7098EF73665FBDB1FD51F72E41BDE51AB8E90B1272150075A1CD' digest from dual
 union all select 53 seq_no,238 file_line,'05D53E1AB89AB38494F22C11AE4F9664694F37FC366796EEA3E91FDD5A7B5C13' digest from dual
 union all select 54 seq_no,239 file_line,'119D79E379A0B028E738C7CE4208677DCCEC3986E525F2B11712D5BFA201942B' digest from dual
 union all select 55 seq_no,240 file_line,'51F93EEE4416E73ACFF2C663FFEFD3D03497F65411C578103F0BA84A05CFB756' digest from dual
 union all select 56 seq_no,241 file_line,'C0A109396478A9830227EF10028B4E78825975204A6C2D53B8808A61A6C83B7E' digest from dual
 union all select 57 seq_no,242 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 58 seq_no,243 file_line,'753DFE2CD9B0194E9F8EF1AED4AE7DC6DD09EB44AAD27728A89096E7E8F55036' digest from dual
 union all select 59 seq_no,244 file_line,'6E24485D2A514B6F28E7BD79B1E82DB15477A799F22673525C0F6CF716C376BD' digest from dual
 union all select 60 seq_no,245 file_line,'9D0FD73504D2B66F101661BF516C58A7A79C2ECF65415996F514C7329E53D429' digest from dual
 union all select 61 seq_no,246 file_line,'265DF84E0FFC5E0AC22C98098D4792FED9B6D0B0F802DCABEE2F9200B84A27A9' digest from dual
 union all select 62 seq_no,247 file_line,'361FB4698761CFF4F91A32C2E93EA20B1CE08C436B2D2C5058633A408B5FA80C' digest from dual
 union all select 63 seq_no,248 file_line,'426CD11B8EE7782723E05AD734BD9D9F6783CB2CF6D9342A6A5043CE3F77D784' digest from dual
 union all select 64 seq_no,249 file_line,'27DEC38E10D76305AF5C0328228F39DBC3CB2D4EEA3D733C9699C1B974E33273' digest from dual
 union all select 65 seq_no,250 file_line,'E27B2AE0297E7E54550AB2A0FDF879F6D994344BD6E3F492CEDA17FF129C18B6' digest from dual
 union all select 66 seq_no,251 file_line,'598394CC7B0CFAC9B79ADA9245D94F7C49BE438D96E5462A6FF616C90940E107' digest from dual
 union all select 67 seq_no,252 file_line,'41495B25EDBC6558F8215B8AA8049730FF08EB0948C24B63AF8958E36910C45B' digest from dual
 union all select 68 seq_no,253 file_line,'2B5D86715FC18ECF65EE21C62CD7124E65FBB1652AE20B8DBEF5738E59232EF1' digest from dual
 union all select 69 seq_no,254 file_line,'397A82653FAFD47D628E2AA32F46825B95AA3B925F4B1E0B36C62240B39DC11F' digest from dual
 union all select 70 seq_no,255 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 71 seq_no,256 file_line,'9BB8A3F4147ECA68EFCC61F0E373DFAE7757A43941DB0F53125C1251E73807DC' digest from dual
 union all select 72 seq_no,257 file_line,'2E47FADDB93C42703EE36EE3019DFDF892706FDE2AAFD6678AFEEAC507B2E2AD' digest from dual
 union all select 73 seq_no,258 file_line,'3350E30A9E2836C7F49D308DC87030123D9A2CFF3A3AB66F4BD913DBF69206D9' digest from dual
 union all select 74 seq_no,259 file_line,'0C1DA30133F8697BB4F80D818696F5671BA2F640D4C7ADEE93E099DA0F726D22' digest from dual
 union all select 75 seq_no,260 file_line,'5D1838337D6092E73C1B7F03732954AED1EB31FAD2D6576E57ED9D868A2E86FB' digest from dual
 union all select 76 seq_no,261 file_line,'798CE93BE02F98EBD76B03A705D1661B3E10A6FD97515B2CA61F9225A18B46E2' digest from dual
 union all select 77 seq_no,262 file_line,'526CD37231978580F6133CC37C6B534EF32711CA03BF2DE71C3C274D44EDF6AD' digest from dual
 union all select 78 seq_no,263 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 79 seq_no,264 file_line,'AD1D7AE76D8C120F330F6B6EA1C1801D7FBE0341A911DE026A19F409848696CC' digest from dual
 union all select 80 seq_no,266 file_line,'D86CE15D593D0CDF02A53F319E2ADB4E8CFD3F0ECF4CEE6C48DA49C94E9DEDB6' digest from dual
 union all select 81 seq_no,267 file_line,'D43680BBB2F4EAD7E3A0D0BAF3EC8BC89371B62DB4BD4878E789205C593F3D08' digest from dual
 union all select 82 seq_no,268 file_line,'3AAE71BB8BB2E7E0FFCFAD1B57FBFBAC952A5B5D3F4CFF71BB7FDE693B71754D' digest from dual
 union all select 83 seq_no,269 file_line,'81A410716A450B08292AF513C939904A615B47A4305609AABDA3948D863F266F' digest from dual
 union all select 84 seq_no,270 file_line,'2B5D86715FC18ECF65EE21C62CD7124E65FBB1652AE20B8DBEF5738E59232EF1' digest from dual
 union all select 85 seq_no,271 file_line,'6BFE342B9ED8A06FAA2EDDC8FF2EB08A58B52A7F61B56F0C2AF193240223E42A' digest from dual
 union all select 86 seq_no,272 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 87 seq_no,274 file_line,'3821427EF212B50CD2BDA5404FBEAA912A314EE14EE66A4CDE1908EB2DBD2B8B' digest from dual
 union all select 88 seq_no,275 file_line,'058681E5BF8A36C3C789DB76E2A67F23E4ED68806D27AAF773082F0A54E8EE9A' digest from dual
 union all select 89 seq_no,276 file_line,'EC10D3B964894071744651299DC6C4FAB066CA37327DC953420520C19EFD99FB' digest from dual
 union all select 90 seq_no,277 file_line,'75805F5A9F9C1B6EDC3B0CED6487E2B542CB3871A8E6B71D8FE4DF519BAAB69A' digest from dual
 union all select 91 seq_no,279 file_line,'C8004CF82EE6907E609F558AF23FC2279AE550407FE88CF879FC01A7519BB982' digest from dual
 union all select 92 seq_no,280 file_line,'ADC04A28A6871D110441601F505162BF68CE9FEE78441158C01017DBB0656125' digest from dual
 union all select 93 seq_no,281 file_line,'B6619D47A15265EE6C14BB0ACE5767BA3B3CBC19D3B7631B44ECCE1E14448FDC' digest from dual
 union all select 94 seq_no,282 file_line,'C42663F5D8E8A55D16E651632A8D8AC21C51AA4EDBFA418D236421788EFBD622' digest from dual
 union all select 95 seq_no,283 file_line,'3C5B1B5DB97B593E463CA766341B87EFDA28BC9BE3CA23ACB830D3FFDCB65CF5' digest from dual
 union all select 96 seq_no,284 file_line,'25E3E03F2B148184E81EEA189ECFA06C90D8B1E63E236CFF74AD605FE75BC304' digest from dual
 union all select 97 seq_no,285 file_line,'07F396FF83BADE1F9CC17273023C3E6A2A85897FF147DFE4DF76552FF6F277EE' digest from dual
 union all select 98 seq_no,286 file_line,'95961A0883C9781006C6D792E4BDF7A464D2EABEFEFB397EDBF92BE3552FB725' digest from dual
 union all select 99 seq_no,287 file_line,'6841155672E2EB39F8F9E5DB70FF37D369F48ED919B49353AF2219EA1E5E07BB' digest from dual
 union all select 100 seq_no,288 file_line,'F9E9D28ACC7DDFE9583813E90AE6A04165DF57AF03EE89C72B89403C1EB6AE98' digest from dual
 union all select 101 seq_no,289 file_line,'2B5D86715FC18ECF65EE21C62CD7124E65FBB1652AE20B8DBEF5738E59232EF1' digest from dual
 union all select 102 seq_no,290 file_line,'9545B8013C3C3F34CC88AF48EEB41B99449EC5B4C2F2AF3BACFF6FFC2439CE24' digest from dual
 union all select 103 seq_no,291 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 104 seq_no,293 file_line,'B8B1116C9CBB45A1B031B92862610969AE4A20518692C20424B4E01F488AD804' digest from dual
 union all select 105 seq_no,294 file_line,'59207CEC07E2B94814349DEE7DA86700E9DCBDAD6EC771288B72FB7B27E46167' digest from dual
 union all select 106 seq_no,295 file_line,'5B311450B511259907C0D13CF364263EE22C994F6CB8CC1CFBD7AB496DCAE017' digest from dual
 union all select 107 seq_no,296 file_line,'4FDE305BBFBE9EDCAD9BF22DB28CB37594BCFEA8DC009E51A35DFC5EF14DA7AF' digest from dual
 union all select 108 seq_no,297 file_line,'A5B639DCBDFBFFD95C0074D3AE5C2FA7B948D153F4D0F287609069D2368D1338' digest from dual
 union all select 109 seq_no,298 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 110 seq_no,300 file_line,'3854265AE3B18FEA8F2BA669FD26FC52E880636A8B8E18ECA834F413E77C0920' digest from dual
 union all select 111 seq_no,301 file_line,'673FF8B086367CC5FE6526C75AA4F42666164456A643AD3AAE1557379E22FCEC' digest from dual
 union all select 112 seq_no,302 file_line,'0EF3B933499405E8B628E2FB05BFAFBB3B4A4DB2ABD4574B09C068BBAA827EB6' digest from dual
 union all select 113 seq_no,303 file_line,'EBA4F341A3E731953BE1C1CB343221F16FB5C9ABCA08056A49EB2F5CA8CF4087' digest from dual
 union all select 114 seq_no,304 file_line,'07882AC8ABC651E59A705CCF0CB7A14CDE443351B1B3648D433BF75D55B72B88' digest from dual
 union all select 115 seq_no,305 file_line,'A86222A7E253F1354331CD8CB12D69A689E4BDB608A13E64B2DC2C369D294168' digest from dual
 union all select 116 seq_no,306 file_line,'4FDE305BBFBE9EDCAD9BF22DB28CB37594BCFEA8DC009E51A35DFC5EF14DA7AF' digest from dual
 union all select 117 seq_no,307 file_line,'2F40326163F0B88B1DE5D34FCDDABA40CF1F4485B2CA02C93C956BEBD3584406' digest from dual
 union all select 118 seq_no,308 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 119 seq_no,310 file_line,'6E79A622A9F833B7C51B624C8C69BA700C84E13AC92AA760E71E027D10C093EB' digest from dual
 union all select 120 seq_no,311 file_line,'D8A5B28126A0F996EFB89488168EA6DC989AD0398240F2682449E02DBFC7936A' digest from dual
 union all select 121 seq_no,312 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 122 seq_no,313 file_line,'DF324F63320D04D92B74440BC65AA6202043FCCC6BE8948D8285162DF7569A4D' digest from dual
 union all select 123 seq_no,314 file_line,'EA0FA1151C49E228000F8FCAA05F80DECD0D7933CC65F1A926C26D5D146B4E69' digest from dual
 union all select 124 seq_no,315 file_line,'620072E6DAF0CC5036180A55E5C41449E335A33330C8B6B985A0B2D73BE8F272' digest from dual
 union all select 125 seq_no,316 file_line,'AFAF9FA10749E005850FEF1634A8208D012038676071A1D270FC6AA499942FE0' digest from dual
 union all select 126 seq_no,317 file_line,'339ED29DB3E67F84B5B8B788101E70A96E7079CDFC3003889A35CBEC035D32BD' digest from dual
 union all select 127 seq_no,318 file_line,'8D3457C0087D45CBD2CE705EEBDE85A0FE3AF9E80949429C9084B69B9FE0BF70' digest from dual
 union all select 128 seq_no,319 file_line,'312F16DAC5325FBAB3AF4821A8B9589E34A7342997C8B4EBFBDD26F2BE8A6249' digest from dual
 union all select 129 seq_no,320 file_line,'A0119D72C2248F6020991F003D34454D45389C7414E0A93E2D9BE4DAF5211190' digest from dual
 union all select 130 seq_no,321 file_line,'0CE1E638F5C2EA697E8407138AD2E37618E2B979A8605846FB5DF8D2F681F96E' digest from dual
 union all select 131 seq_no,322 file_line,'A2F740F38F4C69016FF7BAB3599A1A15263438308E6D83F657D11D136A6E9E5E' digest from dual
), stripped as (
 select line, ltrim(rtrim(text,chr(13)||chr(10)||chr(9)||' '),chr(9)||' ') txt
 from user_source where name='XXBNR_DEV_AP_CHECK' and type='PROCEDURE'
), numbered as (
 select line,txt,row_number() over(order by line) seq_no
 from stripped where txt is not null and substr(txt,1,2)<>'--'
), actual as (
 select line,seq_no,rawtohex(standard_hash(utl_i18n.string_to_raw(
   case when seq_no=1 then regexp_replace(txt,
     '^procedure[[:space:]]+(apps[.])?xxbnr_dev_ap_check[[:space:]]*[(]',
     'PROCEDURE XXBNR_DEV_AP_CHECK(',1,1,'i') else txt end,'AL32UTF8'),'SHA256')) digest
 from numbered
), comparison as (
 select e.file_line,a.line,case when e.digest=a.digest then 0 else 1 end differs
 from expected e full outer join actual a on e.seq_no=a.seq_no
), summary as (
 select count(file_line) expected_lines,count(line) stored_lines,sum(differs) diff_count,
        min(case when differs=1 then file_line end) first_file_line,
        min(case when differs=1 then line end) first_stored_line
 from comparison
)
select count(*) into n from summary where expected_lines=131 and stored_lines=131 and diff_count=0;
 if n<>1 then raise_application_error(-20164,'Unexpected source. Review 71.'); end if;
 select count(*) into n from user_objects where object_name='XXBNR_DEV_AP_CHECK'
 and object_type='PROCEDURE' and status='VALID' and edition_name='V_20261229_1141';
 if n<>1 then raise_application_error(-20165,'Unexpected procedure status or edition'); end if;
 select count(*) into n from apps.fnd_concurrent_programs p join apps.fnd_executables e
 on e.application_id=p.executable_application_id and e.executable_id=p.executable_id
 where p.application_id=20003 and e.application_id=20003
 and p.concurrent_program_name='XXBNR_DEV_AP_CHECK' and e.executable_name='XXBNR_DEV_AP_CHECK'
 and upper(e.execution_file_name)='XXBNR_DEV_AP_CHECK' and e.execution_method_code='I'
 and not exists (select 1 from apps.fnd_concurrent_requests r
 where r.program_application_id=p.application_id and r.concurrent_program_id=p.concurrent_program_id
 and r.phase_code in ('P','R','I'));
 if n<>1 then raise_application_error(-20166,'Check registration or outstanding CHECK requests'); end if;
  execute immediate 'create or replace procedure XXBNR_DEV_AP_CHECK(errbuf out varchar2, retcode out varchar2) authid definer is
  l_tester_id number;
  c_resp_id         constant number       := 50272;
  c_org_id          constant number       := 105;
  c_vendor_id       constant number       := 5872354;
  c_vendor_site_id  constant number       := 352204;
  c_terms_id        constant number       := 10000;
  c_liability_ccid  constant number       := 8271514;
  c_dist_ccid       constant number       := 8253705;
  c_gl_date         constant date         := date ''2026-08-20'';
  c_source          constant varchar2(30) := ''WEB_INVOICE_PORTAL'';

  l_n          number;
  l_login_id   number;
begin
  if nvl(sys_context(''USERENV'',''SESSION_USER''),''?'') <> ''APPS''
     or nvl(sys_context(''USERENV'',''DB_UNIQUE_NAME''),''?'') <> ''CDBDEV''
     or nvl(sys_context(''USERENV'',''CON_NAME''),''?'') <> ''DEV''
     or nvl(sys_context(''USERENV'',''SERVICE_NAME''),''?'') <> ''ebs_DEV'' then
    raise_application_error(-20001,''Wrong DEV target '' ||
      case when nvl(sys_context(''USERENV'',''SESSION_USER''),''?'') <> ''APPS'' then ''SESSION_USER ''
           else '''' end ||
      case when nvl(sys_context(''USERENV'',''DB_UNIQUE_NAME''),''?'') <> ''CDBDEV'' then ''DB_UNIQUE_NAME ''
           else '''' end ||
      case when nvl(sys_context(''USERENV'',''CON_NAME''),''?'') <> ''DEV'' then ''CON_NAME ''
           else '''' end ||
      case when nvl(sys_context(''USERENV'',''SERVICE_NAME''),''?'') <> ''ebs_DEV'' then
        case when sys_context(''USERENV'',''DB_UNIQUE_NAME'')=''CDBDEV''
              and sys_context(''USERENV'',''CON_NAME'')=''DEV''
              and sys_context(''USERENV'',''SESSION_USER'')=''APPS''
              and apps.fnd_global.user_id=1361 and apps.fnd_global.resp_id=50272
              and apps.fnd_global.resp_appl_id=200 and apps.fnd_global.conc_request_id>0
             then ''SERVICE_NAME=['' || substr(nvl(sys_context(''USERENV'',''SERVICE_NAME''),''?''),1,90) || '']''
             else ''SERVICE_NAME'' end
           else '''' end);
  end if;
  select case when count(*)=1 then min(u.user_id) end into l_tester_id from apps.fnd_user u
 join apps.fnd_user_resp_groups_direct d on d.user_id=u.user_id
 join apps.fnd_responsibility r on r.application_id=d.responsibility_application_id
  and r.responsibility_id=d.responsibility_id
 where u.user_name=''B''||chr(38)||''R-USER6A'' and u.user_id=1361
  and r.application_id=200 and r.responsibility_id=50272
  and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date ''4712-12-31'')
  and trunc(sysdate) between trunc(d.start_date) and nvl(trunc(d.end_date),date ''4712-12-31'')
  and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date ''4712-12-31'');
  if l_tester_id is null then
    raise_application_error(-20003,''Expected one active selected tester assignment for Sites'');
  end if;
  if c_resp_id is null or c_resp_id<>50272 then
    raise_application_error(-20004,''Use Sites responsibility 50272'');
  end if;
  -- Require the actual running EBS request and its assigned context.
  l_login_id := apps.fnd_global.login_id;
  if nvl(apps.fnd_global.user_id,-1) <> l_tester_id
     or nvl(apps.fnd_global.resp_id,-1) <> c_resp_id
     or nvl(apps.fnd_global.resp_appl_id,-1) <> 200
     or nvl(apps.fnd_global.conc_request_id,0) <= 0 or nvl(l_login_id,0) <= 0 then
    raise_application_error(-20014,''Authenticated EBS concurrent request required'');
  end if;
  select count(*) into l_n from apps.fnd_concurrent_requests r
    join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
      and p.concurrent_program_id=r.concurrent_program_id
    join apps.fnd_executables e on e.application_id=p.executable_application_id
      and e.executable_id=p.executable_id
    where p.application_id=20003 and e.application_id=20003
      and e.executable_name=''XXBNR_DEV_AP_CHECK'' and upper(e.execution_file_name)=''XXBNR_DEV_AP_CHECK''
      and p.concurrent_program_name=''XXBNR_DEV_AP_CHECK'' and p.enabled_flag=''Y''
      and r.request_id=apps.fnd_global.conc_request_id and r.requested_by=l_tester_id
      and r.responsibility_id=c_resp_id and r.responsibility_application_id=200 and r.phase_code=''R'';
  if l_n <> 1 then
    raise_application_error(-20018,''Running request and responsibility mismatch'');
  end if;
  select count(*) into l_n from apps.fnd_user u
   where u.user_id=l_tester_id and u.user_name<>''SYSADMIN''
    and trunc(sysdate) between trunc(u.start_date) and nvl(trunc(u.end_date),date ''4712-12-31'');
  if l_n<>1 then raise_application_error(-20024,''Expected active named tester''); end if;
  apps.mo_global.init(''SQLAP'');
  if nvl(apps.mo_global.check_access(c_org_id),''N'') <> ''Y'' then
    raise_application_error(-20013,''Responsibility lacks access to OU 105'');
  end if;
  apps.mo_global.set_policy_context(''S'', c_org_id);

  select count(*) into l_n from apps.ap_lookup_codes
    where lookup_type=''SOURCE'' and lookup_code=c_source and enabled_flag=''Y''
      and nvl(start_date_active,date ''1900-01-01'') <= trunc(sysdate)
      and nvl(inactive_date,date ''4712-12-31'') > trunc(sysdate);
  if l_n <> 1 then
    raise_application_error(-20008,''Expected one active Payables SOURCE WEB_INVOICE_PORTAL'');
  end if;

  select count(*) into l_n from apps.hr_operating_units o join apps.gl_ledgers g
    on g.ledger_id=o.set_of_books_id where o.organization_id=c_org_id
    and g.ledger_id=1001 and g.chart_of_accounts_id=101 and g.currency_code=''INR'';
  if l_n<>1 then raise_application_error(-20025,''OU and INR ledger mismatch''); end if;

  select count(*) into l_n from apps.ap_suppliers s
    join apps.ap_supplier_sites_all v on v.vendor_id=s.vendor_id
    where s.vendor_id=c_vendor_id and s.segment1=''87701''
      and v.vendor_site_id=c_vendor_site_id and v.org_id=c_org_id
      and v.vendor_site_code=''51282'' and v.pay_site_flag=''Y''
      and s.enabled_flag=''Y'' and nvl(s.hold_all_payments_flag,''N'')=''N''
      and trunc(sysdate) between nvl(s.start_date_active,date ''1900-01-01'') and nvl(s.end_date_active,date ''4712-12-31'')
      and (v.inactive_date is null or v.inactive_date > trunc(sysdate))
      and v.accts_pay_code_combination_id=c_liability_ccid
      and nvl(v.terms_id,s.terms_id)=c_terms_id;
  if l_n <> 1 then
    raise_application_error(-20009,''SAIL supplier/pay-site/terms/liability check failed'');
  end if;

  select count(distinct application_id) into l_n from apps.gl_period_statuses
    where set_of_books_id=1001 and application_id in (101,200) and closing_status=''O''
      and adjustment_period_flag=''N'' and c_gl_date between start_date and end_date;
  if l_n <> 2 then
    raise_application_error(-20010,''AP and GL periods must both be open for 2026-08-20'');
  end if;

  select count(*) into l_n from apps.gl_code_combinations
    where chart_of_accounts_id=101 and enabled_flag=''Y'' and summary_flag=''N''
      and detail_posting_allowed_flag=''Y''
      and c_gl_date between nvl(start_date_active,date ''1900-01-01'') and nvl(end_date_active,date ''4712-12-31'')
      and ((code_combination_id=c_liability_ccid and account_type=''L'')
        or (code_combination_id=c_dist_ccid and segment2=''71160'' and account_type=''E''));
  if l_n <> 2 then
    raise_application_error(-20011,''Liability or distribution CCID check failed'');
  end if;

  if nvl(apps.fnd_profile.value(''AP_USE_INV_BATCH_CONTROLS''),''?'') <> ''Y'' then
    raise_application_error(-20016,''Expected enabled DEV batch controls'');
  end if;
  select count(*) into l_n from apps.fnd_concurrent_programs where application_id=200
    and concurrent_program_name=''APXIIMPT'' and enabled_flag=''Y'';
  if l_n<>1 then raise_application_error(-20021,''Check APXIIMPT''); end if;
  apps.fnd_file.put_line(apps.fnd_file.log,''PASS'||chr(58)||' DEV EBS context, OU 105, supplier, period, accounts, batch profile. No invoice or import.'');
  retcode:=''0'';
  errbuf:=''Read-only DEV check passed'';
exception when others then
  retcode:=''2'';
  errbuf:=substr(sqlerrm,1,220);
end XXBNR_DEV_AP_CHECK;';
  select count(*) into n from user_objects
   where object_name='XXBNR_DEV_AP_CHECK' and object_type='PROCEDURE'
     and status='VALID' and edition_name='V_20261229_1141';
  if n<>1 then
    raise_application_error(-20165,'Invalid CHECK. Inspect 47 B and approved recovery plan.');
  end if;
  dbms_output.put_line('Procedure VALID. Verify CHECK source with 74.');
end;

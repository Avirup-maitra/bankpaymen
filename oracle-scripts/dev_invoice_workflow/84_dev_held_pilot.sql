-- APPS@DEV TOAD F9. Review the entire block. Dedicated session. DDL commits implicitly.
-- Only after 83 backup and confirmation of DEV isolation, owner authorization and lock reservation.
-- Compiles only. A separate EBS concurrent request is needed for one INR 100 held invoice.
declare
  confirmation constant varchar2(64) := :confirm_held_pilot;
  n number;
begin
  if nvl(confirmation,'?') <> 'DEV_HELD_100_28310104' then
    raise_application_error(-20160,'Missing held pilot authorization');
  end if;
  select count(*) into n from dual where sys_context('USERENV','SESSION_USER')='APPS'
  and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
  and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
  and sys_context('USERENV','CON_NAME')='DEV' and sys_context('USERENV','SERVICE_NAME')='dev'
  and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141'
  and trunc(sysdate)=date '2026-12-31';
  if n<>1 then raise_application_error(-20161,'Unexpected target, edition or day'); end if;
with expected as (
 select 1 seq_no,49 file_line,'C8D5668BF286D09A59EF1200CE6C2CDA1F93F0DE80BCE9507E3D1C8E68C98995' digest from dual
 union all select 2 seq_no,50 file_line,'9A86858633030B1FFF811517155802097AD322426E28442BD6BE8B963174E763' digest from dual
 union all select 3 seq_no,51 file_line,'02A411A21CC2B070C6614CB9275ED1E9C7033245534E88F22289584B16E6F581' digest from dual
 union all select 4 seq_no,52 file_line,'44F1265CC7300007BF67FCBDCE8A5DE787E3881C70B5F87B3FEB11DDEE12E22E' digest from dual
 union all select 5 seq_no,53 file_line,'31387DE535D1417C813F6177BCF8455639513F353C300885F3904CAAD471222A' digest from dual
 union all select 6 seq_no,54 file_line,'442C0F4F4215EA97BF68CAA2DA093A226EE3723E1A6EFC1E9FBB6E496B669BE2' digest from dual
 union all select 7 seq_no,55 file_line,'23EFCE78A8126DA67953296C4CB5E54026208456FAE83EDA0FE18940B4C257E2' digest from dual
 union all select 8 seq_no,56 file_line,'15DB86A60B6B341D1A543879FB92B5008B7E441244C2D55BE4AB99BD41CE81C9' digest from dual
 union all select 9 seq_no,58 file_line,'A0A52BE6B2753C47B7B769242501B1ECCEF48013152086307C30FD1D39FDCFE4' digest from dual
 union all select 10 seq_no,59 file_line,'A145419050B88888B2142F18096CB18626F09FA8A384993CF17CB5F0934E2D6C' digest from dual
 union all select 11 seq_no,60 file_line,'FECC945CAECE86D5744EE0A509F902E05B20096032C922ACAD7E859FBB3222C1' digest from dual
 union all select 12 seq_no,61 file_line,'49429391FE4D4747B7764A4A91C9FBB04A3521993FD40ED2CBC08431A4500BE0' digest from dual
 union all select 13 seq_no,62 file_line,'8462ED41502E89612D1688B2CFCAC74F845696D4CF6F62C848357E0FD6FC977C' digest from dual
 union all select 14 seq_no,63 file_line,'339F9783F86EA9D4CD02E50758B47BF6B2BDCF7DCD1EACA8C011A06B493AD105' digest from dual
 union all select 15 seq_no,64 file_line,'7BC24D2AF41CF3D9258FDAFC54F36984A90EA1ABFB4EF08BC544FB642FF89141' digest from dual
 union all select 16 seq_no,65 file_line,'BFF9E2CD638732356ADCA5725A781B6616B6DA7B8649EE864A42C506D3322F79' digest from dual
 union all select 17 seq_no,66 file_line,'D992B49D73013495822FB7ED2D13D598CA5E90CF9B2CC434B468176DE1BC892B' digest from dual
 union all select 18 seq_no,68 file_line,'4392730C8B77D5C6F2A0FF7D2E6A46632C125387BDE77864CC32405778C01EEE' digest from dual
 union all select 19 seq_no,69 file_line,'FD991293D632CEA96DDDCE4FA40081AC4A16451D01E0C738071E66857FAAD858' digest from dual
 union all select 20 seq_no,70 file_line,'3538896A0D21F0D69554D14B94A2CC5A15B6EDCB2B068086B1D1928B0F7DF456' digest from dual
 union all select 21 seq_no,71 file_line,'A9AFE228C19876DBBC922CC9CECA77C426D8108AB9C1241CCC4A6039AA932375' digest from dual
 union all select 22 seq_no,72 file_line,'FABB4546C5D232FB84EA6D64B0DB29585A831405565C03D780873A7386044645' digest from dual
 union all select 23 seq_no,73 file_line,'188837F9D5FEFA21EB24F3D748CF6BA8D387A7787267FD69199FA6E55E1D0E42' digest from dual
 union all select 24 seq_no,74 file_line,'F2D0587B0C1D88E83E6378031049955BBEB4FAABB9F9C5C8E75F7C93C217F18F' digest from dual
 union all select 25 seq_no,75 file_line,'E9B794E5F53DB2711B1A4C49EFBDB62ABD4FB91214A960C3241411A47230032F' digest from dual
 union all select 26 seq_no,76 file_line,'E6F07D43B5C21DB0FBB9A31FEAC2DC599787763393DD5ACBFAD80E247EB02AD5' digest from dual
 union all select 27 seq_no,77 file_line,'3B72772E51098048BBDAC40ED9C33A376A171196A90EFCB3FD8392719A94600C' digest from dual
 union all select 28 seq_no,78 file_line,'880AD17C5872B70A3050EB7D1B35F2DBF9301F3B573E978A48854BD044886887' digest from dual
 union all select 29 seq_no,79 file_line,'85DDCA182E456D1C21FBF165516DF7A2F119DE37CF439E2705CB786B054E1D46' digest from dual
 union all select 30 seq_no,80 file_line,'300F90B66364D6876C536FE2CE4F2B29530EAEA1DF96BDC504E8776425B47B5D' digest from dual
 union all select 31 seq_no,81 file_line,'8EA1013D5FEDDB406593BA9B79D789E0E9EA02480C5BEAEF32F8E6FE7DD362C1' digest from dual
 union all select 32 seq_no,82 file_line,'0C389DFC126988004D91FDD0575E05AA98256559360E53E7ECDF135E51CA0F87' digest from dual
 union all select 33 seq_no,83 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 34 seq_no,84 file_line,'8E96EBF50B8EB4E32EA901A15407745A3D1B1A483511F78C45A00D2B58435B06' digest from dual
 union all select 35 seq_no,85 file_line,'5AA285FC5B117A98BBA69504AEB0E2ED5F720F34F3BDD1C9DA9E9DCF9D760699' digest from dual
 union all select 36 seq_no,86 file_line,'76732CB1B378BE46351D9EA57BB691F71ED12BD3D1CC5AFF2A742CB506F66AF7' digest from dual
 union all select 37 seq_no,87 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 38 seq_no,88 file_line,'C660C29F80D54322B9766872A8CC35F8CBE8CA226A00D0EC6CA7F57AFC489FD7' digest from dual
 union all select 39 seq_no,89 file_line,'076BD7444449C0049A8F2F518F56DFDD4C6818F097A2073013FC9B342827E550' digest from dual
 union all select 40 seq_no,90 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 41 seq_no,91 file_line,'5B884200ED0C5BA5E3AE0C24B262A596210BE6029DADF28B725BD5E108763A38' digest from dual
 union all select 42 seq_no,92 file_line,'568997A58ECA902ACE2E527804798FD449A744CAA2B80AE0C9FDADDC48C96042' digest from dual
 union all select 43 seq_no,93 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 44 seq_no,94 file_line,'2B2DA2D7405B248598192581B48EF5BF30021EECAE46A4DCE15D095ECA4AD892' digest from dual
 union all select 45 seq_no,95 file_line,'E13A4F480992B45EB47F65F8CA5672F77B92E6C5845DFA7B1D258F8E46E8554D' digest from dual
 union all select 46 seq_no,96 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 47 seq_no,97 file_line,'CE5EAA292270E9DB3E66E82D145389D7CA04938566C27AC044056B3A0A84701A' digest from dual
 union all select 48 seq_no,98 file_line,'336A3683B02A3658ED4D8FE908D7D39FDB1C947C6F1620EF4125376BF28F48CE' digest from dual
 union all select 49 seq_no,99 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 50 seq_no,100 file_line,'A0E9FF278DC854E501179642089ACD9C813AA7BD2C838E1F7DAB6883EAEA0B30' digest from dual
 union all select 51 seq_no,101 file_line,'D3220827B6F69DA8F89A95071F6F61AE79556F0C327823EE6BE4EC12D1A788EE' digest from dual
 union all select 52 seq_no,102 file_line,'122FD8428F540E2BBA134E40B5A5F89E5D863410ED5689114803E13CE525AA91' digest from dual
 union all select 53 seq_no,103 file_line,'0C1F24CD1F0B1746889B133A3ECF7873937D0D3C2A375A9897AB3236D7814A41' digest from dual
 union all select 54 seq_no,104 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 55 seq_no,105 file_line,'DE07AD52D1EF33407D4B1D4E8214814F02EAD4D734F533B6E990EC9FD735C050' digest from dual
 union all select 56 seq_no,106 file_line,'5868F3236178A412B6BFCFE7EB76B2D843064F4EEB22162B001F48D08C45109E' digest from dual
 union all select 57 seq_no,107 file_line,'E991BEE463BAC0BB5F9CA8D8014D000B8DCD78EC13424DDDB230E6BEE1D5BC90' digest from dual
 union all select 58 seq_no,108 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 59 seq_no,109 file_line,'BCAA39A274F620164AE89BCAECBE8AE8F22838CD3A9C98663F0D2271B42A6720' digest from dual
 union all select 60 seq_no,110 file_line,'C7B174A7DE645C479FB38361E4C8EB5300A16407C8DD73CB4BBCF36A2E9BD7BE' digest from dual
 union all select 61 seq_no,111 file_line,'8B46C8EF45764831918D9FB262002AE08516E948B9947FD910BB0AF09E5CE73E' digest from dual
 union all select 62 seq_no,112 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 63 seq_no,115 file_line,'24AA49BABCF6B6BEDB6CD54E36460D37022D35E9541FF91D187F57DBAFC28FBA' digest from dual
 union all select 64 seq_no,116 file_line,'3CE0FA40D8DF7D5819DCFF83A4659050E535EE3208DF38E519A1BBBB24145891' digest from dual
 union all select 65 seq_no,117 file_line,'05D53E1AB89AB38494F22C11AE4F9664694F37FC366796EEA3E91FDD5A7B5C13' digest from dual
 union all select 66 seq_no,118 file_line,'119D79E379A0B028E738C7CE4208677DCCEC3986E525F2B11712D5BFA201942B' digest from dual
 union all select 67 seq_no,119 file_line,'51F93EEE4416E73ACFF2C663FFEFD3D03497F65411C578103F0BA84A05CFB756' digest from dual
 union all select 68 seq_no,120 file_line,'C0A109396478A9830227EF10028B4E78825975204A6C2D53B8808A61A6C83B7E' digest from dual
 union all select 69 seq_no,121 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 70 seq_no,122 file_line,'753DFE2CD9B0194E9F8EF1AED4AE7DC6DD09EB44AAD27728A89096E7E8F55036' digest from dual
 union all select 71 seq_no,123 file_line,'6E24485D2A514B6F28E7BD79B1E82DB15477A799F22673525C0F6CF716C376BD' digest from dual
 union all select 72 seq_no,124 file_line,'9D0FD73504D2B66F101661BF516C58A7A79C2ECF65415996F514C7329E53D429' digest from dual
 union all select 73 seq_no,125 file_line,'265DF84E0FFC5E0AC22C98098D4792FED9B6D0B0F802DCABEE2F9200B84A27A9' digest from dual
 union all select 74 seq_no,126 file_line,'361FB4698761CFF4F91A32C2E93EA20B1CE08C436B2D2C5058633A408B5FA80C' digest from dual
 union all select 75 seq_no,127 file_line,'623F9873B66FD9D72594B84780362BCD946B323B8EC5FD469BB1370F09261BB0' digest from dual
 union all select 76 seq_no,128 file_line,'C33164AA325DC2F83250E892AAB54C89A606C6F933328E50520DEF5604144B91' digest from dual
 union all select 77 seq_no,129 file_line,'14EB29C282BBD88B21DDE3D8C1A920BF7938D131147F184F569274748D19AA73' digest from dual
 union all select 78 seq_no,130 file_line,'8889E415E77533A354A715F185188963CAC6B0B9105C6F04A7D2DB056C2CF921' digest from dual
 union all select 79 seq_no,131 file_line,'41495B25EDBC6558F8215B8AA8049730FF08EB0948C24B63AF8958E36910C45B' digest from dual
 union all select 80 seq_no,132 file_line,'2B5D86715FC18ECF65EE21C62CD7124E65FBB1652AE20B8DBEF5738E59232EF1' digest from dual
 union all select 81 seq_no,133 file_line,'397A82653FAFD47D628E2AA32F46825B95AA3B925F4B1E0B36C62240B39DC11F' digest from dual
 union all select 82 seq_no,134 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 83 seq_no,135 file_line,'9BB8A3F4147ECA68EFCC61F0E373DFAE7757A43941DB0F53125C1251E73807DC' digest from dual
 union all select 84 seq_no,136 file_line,'2E0B88B0ECBE08CB63DDC6FE82CFC1F3FBDA7B1B1629BF1198BA607EDCB070EF' digest from dual
 union all select 85 seq_no,137 file_line,'D0521C1ABC951059A1F12DAE1E6E8152A8CE8D4C465B2C3313070A8160058FF4' digest from dual
 union all select 86 seq_no,138 file_line,'FA978B6BE7E2A749ABCCB9914BE24E3776FEA9B236E023C993651C40C7CEF0EE' digest from dual
 union all select 87 seq_no,139 file_line,'307A64ACA6DF69ED1CADDF903CCBC9C50A5126D94B31CEF75D19AB850677345B' digest from dual
 union all select 88 seq_no,140 file_line,'3A8816F155B620AA6AA8A4BD0875F761D0B6F01DF5FC8F850B1BBA995E17C5A5' digest from dual
 union all select 89 seq_no,141 file_line,'F4C204FD44101CF2CCD9D2C6E8491F983989BCD1CBF57A47E716302480A6FAA3' digest from dual
 union all select 90 seq_no,142 file_line,'F72E57154BA6651FD7E100E4A66F6EC45941747CE14E8AB15EA0EDC9BB6A3BC0' digest from dual
 union all select 91 seq_no,143 file_line,'3350E30A9E2836C7F49D308DC87030123D9A2CFF3A3AB66F4BD913DBF69206D9' digest from dual
 union all select 92 seq_no,144 file_line,'0C1DA30133F8697BB4F80D818696F5671BA2F640D4C7ADEE93E099DA0F726D22' digest from dual
 union all select 93 seq_no,145 file_line,'5D1838337D6092E73C1B7F03732954AED1EB31FAD2D6576E57ED9D868A2E86FB' digest from dual
 union all select 94 seq_no,146 file_line,'798CE93BE02F98EBD76B03A705D1661B3E10A6FD97515B2CA61F9225A18B46E2' digest from dual
 union all select 95 seq_no,147 file_line,'526CD37231978580F6133CC37C6B534EF32711CA03BF2DE71C3C274D44EDF6AD' digest from dual
 union all select 96 seq_no,148 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 97 seq_no,149 file_line,'AD1D7AE76D8C120F330F6B6EA1C1801D7FBE0341A911DE026A19F409848696CC' digest from dual
 union all select 98 seq_no,151 file_line,'D86CE15D593D0CDF02A53F319E2ADB4E8CFD3F0ECF4CEE6C48DA49C94E9DEDB6' digest from dual
 union all select 99 seq_no,152 file_line,'D43680BBB2F4EAD7E3A0D0BAF3EC8BC89371B62DB4BD4878E789205C593F3D08' digest from dual
 union all select 100 seq_no,153 file_line,'3AAE71BB8BB2E7E0FFCFAD1B57FBFBAC952A5B5D3F4CFF71BB7FDE693B71754D' digest from dual
 union all select 101 seq_no,154 file_line,'81A410716A450B08292AF513C939904A615B47A4305609AABDA3948D863F266F' digest from dual
 union all select 102 seq_no,155 file_line,'2B5D86715FC18ECF65EE21C62CD7124E65FBB1652AE20B8DBEF5738E59232EF1' digest from dual
 union all select 103 seq_no,156 file_line,'6BFE342B9ED8A06FAA2EDDC8FF2EB08A58B52A7F61B56F0C2AF193240223E42A' digest from dual
 union all select 104 seq_no,157 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 105 seq_no,159 file_line,'3821427EF212B50CD2BDA5404FBEAA912A314EE14EE66A4CDE1908EB2DBD2B8B' digest from dual
 union all select 106 seq_no,160 file_line,'058681E5BF8A36C3C789DB76E2A67F23E4ED68806D27AAF773082F0A54E8EE9A' digest from dual
 union all select 107 seq_no,161 file_line,'EC10D3B964894071744651299DC6C4FAB066CA37327DC953420520C19EFD99FB' digest from dual
 union all select 108 seq_no,162 file_line,'75805F5A9F9C1B6EDC3B0CED6487E2B542CB3871A8E6B71D8FE4DF519BAAB69A' digest from dual
 union all select 109 seq_no,164 file_line,'C8004CF82EE6907E609F558AF23FC2279AE550407FE88CF879FC01A7519BB982' digest from dual
 union all select 110 seq_no,165 file_line,'ADC04A28A6871D110441601F505162BF68CE9FEE78441158C01017DBB0656125' digest from dual
 union all select 111 seq_no,166 file_line,'B6619D47A15265EE6C14BB0ACE5767BA3B3CBC19D3B7631B44ECCE1E14448FDC' digest from dual
 union all select 112 seq_no,167 file_line,'C42663F5D8E8A55D16E651632A8D8AC21C51AA4EDBFA418D236421788EFBD622' digest from dual
 union all select 113 seq_no,168 file_line,'3C5B1B5DB97B593E463CA766341B87EFDA28BC9BE3CA23ACB830D3FFDCB65CF5' digest from dual
 union all select 114 seq_no,169 file_line,'25E3E03F2B148184E81EEA189ECFA06C90D8B1E63E236CFF74AD605FE75BC304' digest from dual
 union all select 115 seq_no,170 file_line,'07F396FF83BADE1F9CC17273023C3E6A2A85897FF147DFE4DF76552FF6F277EE' digest from dual
 union all select 116 seq_no,171 file_line,'95961A0883C9781006C6D792E4BDF7A464D2EABEFEFB397EDBF92BE3552FB725' digest from dual
 union all select 117 seq_no,172 file_line,'6841155672E2EB39F8F9E5DB70FF37D369F48ED919B49353AF2219EA1E5E07BB' digest from dual
 union all select 118 seq_no,173 file_line,'F9E9D28ACC7DDFE9583813E90AE6A04165DF57AF03EE89C72B89403C1EB6AE98' digest from dual
 union all select 119 seq_no,174 file_line,'2B5D86715FC18ECF65EE21C62CD7124E65FBB1652AE20B8DBEF5738E59232EF1' digest from dual
 union all select 120 seq_no,175 file_line,'9545B8013C3C3F34CC88AF48EEB41B99449EC5B4C2F2AF3BACFF6FFC2439CE24' digest from dual
 union all select 121 seq_no,176 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 122 seq_no,178 file_line,'B8B1116C9CBB45A1B031B92862610969AE4A20518692C20424B4E01F488AD804' digest from dual
 union all select 123 seq_no,179 file_line,'59207CEC07E2B94814349DEE7DA86700E9DCBDAD6EC771288B72FB7B27E46167' digest from dual
 union all select 124 seq_no,180 file_line,'5B311450B511259907C0D13CF364263EE22C994F6CB8CC1CFBD7AB496DCAE017' digest from dual
 union all select 125 seq_no,181 file_line,'4FDE305BBFBE9EDCAD9BF22DB28CB37594BCFEA8DC009E51A35DFC5EF14DA7AF' digest from dual
 union all select 126 seq_no,182 file_line,'A5B639DCBDFBFFD95C0074D3AE5C2FA7B948D153F4D0F287609069D2368D1338' digest from dual
 union all select 127 seq_no,183 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 128 seq_no,185 file_line,'3854265AE3B18FEA8F2BA669FD26FC52E880636A8B8E18ECA834F413E77C0920' digest from dual
 union all select 129 seq_no,186 file_line,'673FF8B086367CC5FE6526C75AA4F42666164456A643AD3AAE1557379E22FCEC' digest from dual
 union all select 130 seq_no,187 file_line,'0EF3B933499405E8B628E2FB05BFAFBB3B4A4DB2ABD4574B09C068BBAA827EB6' digest from dual
 union all select 131 seq_no,188 file_line,'EBA4F341A3E731953BE1C1CB343221F16FB5C9ABCA08056A49EB2F5CA8CF4087' digest from dual
 union all select 132 seq_no,189 file_line,'07882AC8ABC651E59A705CCF0CB7A14CDE443351B1B3648D433BF75D55B72B88' digest from dual
 union all select 133 seq_no,190 file_line,'A86222A7E253F1354331CD8CB12D69A689E4BDB608A13E64B2DC2C369D294168' digest from dual
 union all select 134 seq_no,191 file_line,'4FDE305BBFBE9EDCAD9BF22DB28CB37594BCFEA8DC009E51A35DFC5EF14DA7AF' digest from dual
 union all select 135 seq_no,192 file_line,'2F40326163F0B88B1DE5D34FCDDABA40CF1F4485B2CA02C93C956BEBD3584406' digest from dual
 union all select 136 seq_no,193 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 137 seq_no,196 file_line,'638937E4D5E00DE6DBDFBBCC5230D9595A84E9DC4C203FFAAEC6DB1964970169' digest from dual
 union all select 138 seq_no,197 file_line,'9571563BE8B191701B17A9EF64DA0FBCA8EADFD736549A529DFB499991728B64' digest from dual
 union all select 139 seq_no,198 file_line,'50948B34C7F722D9CCE65ABB08655AC5FBBD88A7774C4769DEEE9B5AC1F1F65A' digest from dual
 union all select 140 seq_no,199 file_line,'C5C15F70FE8777C41D6131CD1575808E895E3FBCA2E0964701D8F09B8E12FEC1' digest from dual
 union all select 141 seq_no,200 file_line,'7153558F2B9545CEC06083EC94DA8EE166E12420EFCDA329DD0A0471894651E3' digest from dual
 union all select 142 seq_no,201 file_line,'FE95B5AC9AAAB9B8A46929A10B386AB59BCE96433C678EBCBFCA74FA5C47F12A' digest from dual
 union all select 143 seq_no,202 file_line,'9247F191A485D20E1CB35D2E3D81DA18F6EAB9BEF89F988B5AE5129788CB6510' digest from dual
 union all select 144 seq_no,203 file_line,'8D569D86C934A7D653B3B27D5085AD44BAD715EB78F60C02B442BC3729C42689' digest from dual
 union all select 145 seq_no,204 file_line,'7153558F2B9545CEC06083EC94DA8EE166E12420EFCDA329DD0A0471894651E3' digest from dual
 union all select 146 seq_no,205 file_line,'F70D2F0D5CC8148D07CC73720A47E9EAA6A0F547F8E6765B1CD242920D0EA1AF' digest from dual
 union all select 147 seq_no,206 file_line,'08A731B2C98D5DCAB746B3299385CCB07763DE59B53302E25F8DDB6F45269C51' digest from dual
 union all select 148 seq_no,207 file_line,'48A2A302BEAD6DBBE1CEC3BB0B68AD9D6F2E857BC3BCF8AAF6335A264512326C' digest from dual
 union all select 149 seq_no,208 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 150 seq_no,210 file_line,'6E79A622A9F833B7C51B624C8C69BA700C84E13AC92AA760E71E027D10C093EB' digest from dual
 union all select 151 seq_no,211 file_line,'D8A5B28126A0F996EFB89488168EA6DC989AD0398240F2682449E02DBFC7936A' digest from dual
 union all select 152 seq_no,212 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 153 seq_no,213 file_line,'83B91BCC2DCE1D91551862BE2E59ED35F099709EF129DB5B5B96F3BCE6FA1E96' digest from dual
 union all select 154 seq_no,214 file_line,'08A731B2C98D5DCAB746B3299385CCB07763DE59B53302E25F8DDB6F45269C51' digest from dual
 union all select 155 seq_no,215 file_line,'99D91DA10AFAEE300932BD743987E73A39A5252CCAB5097DA1004225B678BAB6' digest from dual
 union all select 156 seq_no,216 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 157 seq_no,217 file_line,'1E72708C25CD8E19D17BC374CB255554553AFA2706DB4D8F0555F6AE72F8C7E5' digest from dual
 union all select 158 seq_no,219 file_line,'7D667E3C1614DF1E46A50C5E7F418FC763B2B05C29E04EB4BC05F086B7168ACE' digest from dual
 union all select 159 seq_no,220 file_line,'B532FDC31F856F79BFCDBA0B06E82D43594479F3494E2C9E933F492081EF4150' digest from dual
 union all select 160 seq_no,221 file_line,'620072E6DAF0CC5036180A55E5C41449E335A33330C8B6B985A0B2D73BE8F272' digest from dual
 union all select 161 seq_no,222 file_line,'009CDCA3C2D0185F49828A96EDFFAE8B9281B044B1E30DA3EA9E0344617A4F57' digest from dual
 union all select 162 seq_no,223 file_line,'EA6611DF077640C34A24B3F41E9418D1B76C9F39DBEFF7F3339A21A4DC5C9994' digest from dual
 union all select 163 seq_no,224 file_line,'D8E9EF243EF685819A5019B0F6D4D07BE3A07480650C4E040195FADCBBA08347' digest from dual
 union all select 164 seq_no,225 file_line,'89179FA6DB59D5277E59C036F877EBB7DD814D340EF49C086F6E1714104849DF' digest from dual
 union all select 165 seq_no,226 file_line,'27380C4ED7B36DA91AA8FB86BE0EC75B23FA7267E1441EE88D02540AE9ED358A' digest from dual
 union all select 166 seq_no,227 file_line,'5EFC570D21AF6104D8B0DB46D0BB51DE0C56100164F58F5C35AE69A367654686' digest from dual
 union all select 167 seq_no,229 file_line,'DCA3EC9C53833155545ECAABB6C81240A16C20B3486CE3CAA06AF235907F5A32' digest from dual
 union all select 168 seq_no,230 file_line,'DD1A6FF41E06A16F950B923720C03CAC74CC68CF3F81A88C8CB82D012808AADC' digest from dual
 union all select 169 seq_no,231 file_line,'2444F233BF433CC796BC27B402E9678F023B473FF93FDE8841F5DDB34D3ADA8D' digest from dual
 union all select 170 seq_no,232 file_line,'BB2A8C7692DA6BD7A9C6BC4D49DA503FDB8E1CC3EBF046C71BB826032FFA2857' digest from dual
 union all select 171 seq_no,233 file_line,'A78B856561CAAB72651A6E998F0EA99357572AD05803B3C0B01D3D487F0BB513' digest from dual
 union all select 172 seq_no,234 file_line,'89445EA08B55421FAA49919A5FD272E9A520F701B479D6084847E161CA5B7711' digest from dual
 union all select 173 seq_no,235 file_line,'36B3151C77B867A50F1696927F7C1B980E66814F14B1FB8AD6AC43D0BF95E7D9' digest from dual
 union all select 174 seq_no,236 file_line,'C482D5374C55D026681704A3847D46BA01205585E1BF23A61C502C548F5B36F5' digest from dual
 union all select 175 seq_no,237 file_line,'9BE4B568124BEAD656A6E1A8D9B96209A9C964172E2145787152CF992F20AF3B' digest from dual
 union all select 176 seq_no,238 file_line,'E3298393FE39B7D0414308D6930C44A53D28A220A5638B49F5D8B60172B8C390' digest from dual
 union all select 177 seq_no,240 file_line,'5F8DEECD3C39BCA1CE35232F8DCB0B943A6091E6A25C1C7A99B4AA8756C8A525' digest from dual
 union all select 178 seq_no,241 file_line,'EE5AE9012DF688015BC751D3ECBEA89C88FA166EB6F4F78A3570D5DFEB6B33E3' digest from dual
 union all select 179 seq_no,242 file_line,'76EFAE6AEEC405265E94920A7F36DAF00B787B85614906099C8E2785B046197E' digest from dual
 union all select 180 seq_no,243 file_line,'A78B856561CAAB72651A6E998F0EA99357572AD05803B3C0B01D3D487F0BB513' digest from dual
 union all select 181 seq_no,244 file_line,'89445EA08B55421FAA49919A5FD272E9A520F701B479D6084847E161CA5B7711' digest from dual
 union all select 182 seq_no,245 file_line,'2B70615AF38C8DB4B0EFD95868A0CEA4BAE0784B1F96304ADA31DBA09D69054D' digest from dual
 union all select 183 seq_no,246 file_line,'67EB26C19D5F8557D4D73091734BF17C95B9E561E4AA15158F838EC035E4C0A4' digest from dual
 union all select 184 seq_no,247 file_line,'E3298393FE39B7D0414308D6930C44A53D28A220A5638B49F5D8B60172B8C390' digest from dual
 union all select 185 seq_no,251 file_line,'51AF7A732857AB1974E854718BCD6432739A436FA611EB17F7BBCE9FFD6A9F2D' digest from dual
 union all select 186 seq_no,252 file_line,'EB0DD53D9157F721F7F11E9D86D1C097E0780B5C19CF42DEA291BCF5012448B8' digest from dual
 union all select 187 seq_no,253 file_line,'C1527426A396F3CBEE494C6A1F396B6E1E49A5F90196E1C73918FF4CB4ECB566' digest from dual
 union all select 188 seq_no,254 file_line,'DAAF56CFFCA444CA6B31343A32269DAFC87BE704FF9EE40EC12199F1AC50144D' digest from dual
 union all select 189 seq_no,255 file_line,'82D40AD760917FC1DF86B126C3C0B46D8C6C27BA565A18ECCF56C3AEABB5B895' digest from dual
 union all select 190 seq_no,256 file_line,'969CC82B3DBF768BDBD44756A42EADAEED9642C5BD6F035073BCCD18EF437F49' digest from dual
 union all select 191 seq_no,257 file_line,'62AA696058A36EF0E700881388A142991244ECA97C93A27542EBD997AF0E5175' digest from dual
 union all select 192 seq_no,258 file_line,'E719200EC83B642550633ABD0823CCDB2F172ABE7E3AB7EF41A1FE50C594B0E8' digest from dual
 union all select 193 seq_no,259 file_line,'6C30F77A1E61AF4EEE0CE2DDFBF8037E76C2F5D32A3B1FA848286FAD82A975D6' digest from dual
 union all select 194 seq_no,260 file_line,'675E1B73DBA7F58E083D179FBCF745673A4CA12DF81C9E669DD5F3EB33FF0E60' digest from dual
 union all select 195 seq_no,261 file_line,'DC50D14793A4DB3AAC39981CCC2FA9D1C66FCA6FEF06521A7A0779752F3F3A5F' digest from dual
 union all select 196 seq_no,262 file_line,'5A97B5415836AA904C3BC3B2C4E3E29B8B7B680B66678C27B8614B502526F55A' digest from dual
 union all select 197 seq_no,263 file_line,'FFC0219B2AA08CB88189B2243539D91AF65469EF8D33D5D0AEE1A3F50268B583' digest from dual
 union all select 198 seq_no,264 file_line,'E72F55E7D49352DD70E1B4D45D59F497C2994079597F5BC54B620A1621D105F2' digest from dual
 union all select 199 seq_no,265 file_line,'069E0B638989FC3979E1525CC0A21A14A92C06EACB4B5A218AD8E06A4AD13FB7' digest from dual
 union all select 200 seq_no,266 file_line,'F2E75CA93F4C1F3FA06A32C228369BC4CB26E71679ED34FD702796D96AABEFE4' digest from dual
 union all select 201 seq_no,267 file_line,'60157247950D78A554E83295F8D81F1D10C5AE3CA15C9CB39819FF96E7A654D8' digest from dual
 union all select 202 seq_no,268 file_line,'5CF7B682E690995648968594AA9027128D0ADA2BB299815246F741810067C3E1' digest from dual
 union all select 203 seq_no,269 file_line,'231958C19A6910F2D3B0BDAC1E9DB520DD0B881B2B52110A838D1A2444A7A81F' digest from dual
 union all select 204 seq_no,271 file_line,'D25BC6160A370FEE5AFF5438FEE77C50DD9220A065BBDA66851ABD01FFB27854' digest from dual
 union all select 205 seq_no,272 file_line,'1A2A6843809B2D5F416E827D4BC648BBBBE7A9C6C92594700751C675FC6F9420' digest from dual
 union all select 206 seq_no,273 file_line,'0A55547969CC6DBEE16CBD41E9D183DF9E859D0B778EE397A95DBC20F5E801D8' digest from dual
 union all select 207 seq_no,274 file_line,'7CC5CD4E232652756C0AB6C923476CAEC693D5E479DB72AE7693AA9F3639BC30' digest from dual
 union all select 208 seq_no,277 file_line,'E03086823DD8044941E353DD3D4AFB074756F16549D95AC27B55CF46FABEC4EF' digest from dual
 union all select 209 seq_no,278 file_line,'99A0769786F0EFABF3756F6FB47E37D4190B30FCC4D5E3B21B58D868AE030F18' digest from dual
 union all select 210 seq_no,279 file_line,'B5DA890B8D7E167209F07A852A30036B80DB98F0A25357D9B0342A45B260FD66' digest from dual
 union all select 211 seq_no,280 file_line,'7C8F1D9F6E55EE7DAAEE640BA853CB785E296FDBAD9F951BB35B74B823775798' digest from dual
 union all select 212 seq_no,281 file_line,'ABA29997E3A57AEF82A31CE2307B1C2B03C83C72892044625482231BCB0F456B' digest from dual
 union all select 213 seq_no,282 file_line,'78B72F5C78A7C45575F669D81A0242C1F09E88FDE0070DCDF1AC7813FA571A5E' digest from dual
 union all select 214 seq_no,283 file_line,'6ED7072BE329884688409F29B1EE668D3901F96DCB969ADA1767EA8D9D6C0651' digest from dual
 union all select 215 seq_no,284 file_line,'315A4D9CE4732560BD3D0CF83FA8F8E487F8ACFC430E65D76DA73AD6F9BF6DA5' digest from dual
 union all select 216 seq_no,285 file_line,'364647C86405C505850634A548A540E7738F7690D7E5F7D744EDF0BA1DBBC575' digest from dual
 union all select 217 seq_no,286 file_line,'339ED29DB3E67F84B5B8B788101E70A96E7079CDFC3003889A35CBEC035D32BD' digest from dual
 union all select 218 seq_no,287 file_line,'EA1F42D95A922049AE30CF2B25E3B50729BB8BAD86604278F0DE7429099226A8' digest from dual
 union all select 219 seq_no,288 file_line,'312F16DAC5325FBAB3AF4821A8B9589E34A7342997C8B4EBFBDD26F2BE8A6249' digest from dual
 union all select 220 seq_no,289 file_line,'1A2A6843809B2D5F416E827D4BC648BBBBE7A9C6C92594700751C675FC6F9420' digest from dual
 union all select 221 seq_no,290 file_line,'A0119D72C2248F6020991F003D34454D45389C7414E0A93E2D9BE4DAF5211190' digest from dual
 union all select 222 seq_no,291 file_line,'5B9A55060A8B841CE84DE6D12E562312802C8F154582B17B855D2A4CC0F4B574' digest from dual
 union all select 223 seq_no,292 file_line,'960B55EAF051DF347C27579D16759120295F2F53D00C8E88B5F8A0FF4CEC0BE9' digest from dual
), stripped as (
 select line, ltrim(rtrim(text,chr(13)||chr(10)||chr(9)||' '),chr(9)||' ') txt
 from user_source where name='XXBNR_DEV_AP_PROOF' and type='PROCEDURE'
), numbered as (
 select line,txt,row_number() over(order by line) seq_no
 from stripped where txt is not null and substr(txt,1,2)<>'--'
), actual as (
 select line,seq_no,rawtohex(standard_hash(utl_i18n.string_to_raw(
   case when seq_no=1 then regexp_replace(txt,
     '^procedure[[:space:]]+(apps[.])?xxbnr_dev_ap_proof[[:space:]]*[(]',
     'PROCEDURE XXBNR_DEV_AP_PROOF(',1,1,'i') else txt end,'AL32UTF8'),'SHA256')) digest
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
select count(*) into n from summary where expected_lines=223 and stored_lines=223 and diff_count=0;
  if n<>1 then raise_application_error(-20162,'Source changed. Inspect 77.'); end if;
  select count(*) into n from user_objects where object_name='XXBNR_DEV_AP_PROOF'
    and object_type='PROCEDURE' and status='VALID' and edition_name='V_20261229_1141';
  if n<>1 then raise_application_error(-20163,'Unexpected installed proof'); end if;
  select count(*) into n from user_tab_privs_made where table_name='XXBNR_DEV_AP_PROOF';
  if n<>0 then raise_application_error(-20164,'Unexpected proof grants'); end if;
  select count(*) into n from user_dependencies where referenced_owner='APPS'
   and referenced_name='XXBNR_DEV_AP_PROOF' and referenced_type='PROCEDURE';
  if n<>0 then raise_application_error(-20165,'Review dependencies'); end if;
with pilot as (
 select 'WEB-DEV-SAIL-28310104' invoice_num,'TEST-SAIL-28310104' batch_name,
        'INVREQ-20261231-7D51A963CB028FE4' web_ref
 from dual
 where sys_context('USERENV','SESSION_USER')='APPS'
 and sys_context('USERENV','CURRENT_SCHEMA')='APPS'
 and sys_context('USERENV','DB_UNIQUE_NAME')='CDBDEV'
 and sys_context('USERENV','CON_NAME')='DEV'
 and sys_context('USERENV','SERVICE_NAME')='dev'
 and sys_context('USERENV','CURRENT_EDITION_NAME')='V_20261229_1141'
), facts as (
 select (select count(*) from apps.fnd_concurrent_requests r
 join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
 and p.concurrent_program_id=r.concurrent_program_id
 where r.request_id=28310104 and r.requested_by=1361 and r.responsibility_id=50272
 and r.responsibility_application_id=200 and p.application_id=20003
 and p.concurrent_program_name='XXBNR_DEV_AP_CHECK' and r.phase_code='C'
 and r.status_code='C' and r.actual_completion_date is not null) check_pass,
 (select count(*) from apps.ap_invoices_all i where
 (i.vendor_id=5872354 and i.invoice_num=t.invoice_num) or i.reference_key5=t.web_ref) ap_hits,
 (select count(*) from apps.ap_invoices_interface i where
 (i.vendor_id=5872354 and i.invoice_num=t.invoice_num) or i.reference_key5=t.web_ref) interface_hits,
 (select count(*) from apps.ap_batches_all b where b.batch_name=t.batch_name) batch_hits,
 (select count(*) from all_objects where object_name='XXBNR_DEV_AP_PROOF') proof_objects,
 (select count(*) from apps.fnd_executables where executable_name='XXBNR_DEV_AP_PROOF' or upper(execution_file_name) in ('XXBNR_DEV_AP_PROOF','APPS.XXBNR_DEV_AP_PROOF')) proof_exes,
 (select count(*) from apps.fnd_concurrent_programs where concurrent_program_name='XXBNR_DEV_AP_PROOF') proof_programs,
 (select count(*) from all_tab_privs where table_schema='SYS' and table_name='DBMS_LOCK'
 and privilege='EXECUTE' and grantee in ('APPS','PUBLIC')) lock_grants,
 (select count(distinct table_name) from all_tab_columns where owner='AP'
 and table_name in ('AP_INVOICES_ALL','AP_INVOICES_INTERFACE')
 and column_name='REFERENCE_KEY5' and data_length>=32) ref_columns,
 to_char(sysdate,'YYYY-MM-DD') db_day, t.*
 from pilot t
)
select count(*) into n from facts where check_pass=1 and ap_hits=0 and interface_hits=0
 and batch_hits=0 and proof_objects=1 and proof_exes=0 and proof_programs=0
 and lock_grants>0 and ref_columns=2;
  if n<>1 then raise_application_error(-20166,'Review duplicates, registration and CHECK evidence'); end if;
  select count(*) into n from apps.ap_hold_codes c
    join apps.ap_lookup_codes l on l.lookup_type='HOLD CODE' and l.lookup_code=c.hold_lookup_code
   where c.hold_lookup_code='BNR DEV NO PAY' and c.hold_type='INVOICE HOLD REASON'
     and c.user_releaseable_flag='N' and c.postable_flag='N'
     and c.inactive_date is null and l.displayed_field='BNR DEV NO PAY' and l.enabled_flag='Y'
     and (l.start_date_active is null or l.start_date_active<=sysdate)
     and (l.inactive_date is null or l.inactive_date>sysdate);
  if n<>1 then raise_application_error(-20028,'Missing or ambiguous DEV invoice hold'); end if;
  execute immediate 'create or replace procedure XXBNR_DEV_AP_PROOF(errbuf out varchar2, retcode out varchar2) authid definer is
  c_ebs_user_id     constant number       := 1361;
  c_resp_id         constant number       := 50272;
  c_web_ref         constant varchar2(32) := ''INVREQ-20261231-7D51A963CB028FE4'';
  c_invoice_num     constant varchar2(50) := ''WEB-DEV-SAIL-28310104'';
  c_batch_name      constant varchar2(50) := ''TEST-SAIL-28310104'';

  c_org_id          constant number       := 105;
  c_vendor_id       constant number       := 5872354;
  c_vendor_site_id  constant number       := 352204;
  c_terms_id        constant number       := 10000;
  c_liability_ccid  constant number       := 8271514;
  c_dist_ccid       constant number       := 8253705;
  c_gl_date         constant date         := date ''2026-08-20'';
  c_amount          constant number(18,2) := 100.00;
  c_hold_code       constant varchar2(25) := ''BNR DEV NO PAY'';
  c_hold_reason     constant varchar2(80) := ''DEV synthetic invoice - exclude from payment'';
  c_source          constant varchar2(30) := ''WEB_INVOICE_PORTAL'';

  approved_day constant date := date ''2026-12-31'';
  l_n          number;
  l_group_id   number;
  l_inv_id     number;
  l_line_id    number;
  l_login_id   number;
  l_batch_arg  varchar2(100);
  l_req_id     number;
begin
  if nvl(sys_context(''USERENV'',''SESSION_USER''),''?'') <> ''APPS''
     or nvl(sys_context(''USERENV'',''DB_UNIQUE_NAME''),''?'') <> ''CDBDEV''
     or nvl(sys_context(''USERENV'',''CON_NAME''),''?'') <> ''DEV''
     or nvl(sys_context(''USERENV'',''SERVICE_NAME''),''?'') <> ''ebs_DEV''
     or nvl(sys_context(''USERENV'',''CURRENT_EDITION_NAME''),''?'') <> ''V_20261229_1141'' then
    raise_application_error(-20001,''Wrong DEV target'');
  end if;
  if approved_day is null or trunc(sysdate)<>approved_day then
    raise_application_error(-20022,''Outside approved DEV proof day'');
  end if;
  if c_ebs_user_id is null or c_ebs_user_id <> 1361 then
    raise_application_error(-20003,''Expected DEV tester 1361'');
  end if;
  if c_resp_id is null or c_resp_id <> 50272 then
    raise_application_error(-20004,''Use an approved SITES-OU 105 Payables responsibility (50272)'');
  end if;
  if c_web_ref is null or length(c_web_ref) <> 32
     or not regexp_like(c_web_ref,''^INVREQ-[0-9]{8}-[A-F0-9]{16}$'',''c'')
     or c_web_ref = ''INVREQ-20261230-727E60D070EA37DF'' then
    raise_application_error(-20005,''Fresh 32-char INVREQ reference required (cannot reuse MOCK draft)'');
  end if;
  if trim(c_invoice_num) is null or c_invoice_num <> upper(trim(c_invoice_num)) or lengthb(c_invoice_num) not between 1 and 50
     or upper(trim(c_invoice_num)) = ''WEB-DEV-PILOT-261230-01'' then
    raise_application_error(-20006,''Fresh invoice_num required (cannot reuse MOCK draft)'');
  end if;
  if trim(c_batch_name) is null or c_batch_name <> upper(trim(c_batch_name)) or lengthb(c_batch_name) not between 1 and 50
     or upper(trim(c_batch_name)) = ''TEST-SAIL-261230-01'' then
    raise_application_error(-20007,''Fresh batch_name (<=50 bytes) required (cannot reuse MOCK draft)'');
  end if;

  -- Require the actual running EBS request and its assigned context before DML.
  l_login_id := apps.fnd_global.login_id;
  if nvl(apps.fnd_global.user_id,-1) <> c_ebs_user_id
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
    where p.application_id=20003 and e.application_id=20003 and e.execution_method_code=''I''
      and e.executable_name=''XXBNR_DEV_AP_PROOF'' and upper(e.execution_file_name)=''XXBNR_DEV_AP_PROOF''
      and p.concurrent_program_name=''XXBNR_DEV_AP_PROOF'' and p.enabled_flag=''Y''
      and r.request_id=apps.fnd_global.conc_request_id and r.requested_by=c_ebs_user_id
      and r.responsibility_id=c_resp_id and r.responsibility_application_id=200 and r.phase_code=''R'';
  if l_n <> 1 then
    raise_application_error(-20018,''Running request and responsibility mismatch'');
  end if;
  select count(*) into l_n from apps.fnd_user u
   join apps.fnd_user_resp_groups_direct d on d.user_id=u.user_id
   join apps.fnd_responsibility r on r.application_id=d.responsibility_application_id
    and r.responsibility_id=d.responsibility_id
   where u.user_id=c_ebs_user_id and u.user_name=''B''||chr(38)||''R-USER6A''
    and r.application_id=200 and r.responsibility_id=c_resp_id
    and trunc(sysdate) between trunc(d.start_date) and nvl(trunc(d.end_date),date ''4712-12-31'')
    and trunc(sysdate) between trunc(r.start_date) and nvl(trunc(r.end_date),date ''4712-12-31'')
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

  -- Fixed site-reserved user lock. Release on transaction end. Never release another session''s lock.
  l_n:=sys.dbms_lock.request(id=>817421053,lockmode=>6,timeout=>0,release_on_commit=>true);
  if nvl(l_n,-1)<>0 then raise_application_error(-20023,''Proof lock unavailable''); end if;
  select count(*) into l_n from (
    select 1 from apps.ap_invoices_all
      where (vendor_id=c_vendor_id and invoice_num=upper(trim(c_invoice_num)))
         or (reference_key5=c_web_ref)
    union all
    select 1 from apps.ap_invoices_interface
      where (vendor_id=c_vendor_id and invoice_num=upper(trim(c_invoice_num)))
         or (reference_key5=c_web_ref));
  if l_n <> 0 then
    raise_application_error(-20012,''Duplicate invoice_num or REFERENCE_KEY5 already exists'');
  end if;

  if nvl(apps.fnd_profile.value(''AP_USE_INV_BATCH_CONTROLS''),''?'') <> ''Y'' then
    raise_application_error(-20016,''Expected enabled DEV batch controls'');
  end if;
  select count(*) into l_n from apps.ap_batches_all where batch_name=c_batch_name;
  if l_n <> 0 then
    raise_application_error(-20017,''Proof batch name already exists'');
  end if;
  l_batch_arg := c_batch_name;

  select count(*) into l_n from apps.fnd_concurrent_programs
   where application_id=200 and concurrent_program_name=''APXIIMPT'' and enabled_flag=''Y'';
  if l_n<>1 then raise_application_error(-20021,''Check APXIIMPT''); end if;
  -- Require the dedicated DEV hold before allocating any interface IDs.
  select count(*) into l_n from apps.ap_hold_codes c
    join apps.ap_lookup_codes l on l.lookup_type=''HOLD CODE'' and l.lookup_code=c.hold_lookup_code
   where c.hold_lookup_code=c_hold_code and c.hold_type=''INVOICE HOLD REASON''
     and c.user_releaseable_flag=''N'' and c.postable_flag=''N''
     and c.inactive_date is null and l.displayed_field=c_hold_code and l.enabled_flag=''Y''
     and (l.start_date_active is null or l.start_date_active<=sysdate)
     and (l.inactive_date is null or l.inactive_date>sysdate);
  if l_n<>1 then raise_application_error(-20028,''Missing or ambiguous DEV invoice hold''); end if;
  -- Only the first eligible request can attempt this pilot. Refuse concurrent source-wide imports.
  select count(*) into l_n from apps.fnd_concurrent_requests r
   join apps.fnd_concurrent_programs p on p.application_id=r.program_application_id
    and p.concurrent_program_id=r.concurrent_program_id
   where (p.application_id=20003 and p.concurrent_program_name=''XXBNR_DEV_AP_PROOF''
          and r.requested_by=c_ebs_user_id and r.responsibility_id=c_resp_id
          and r.request_id<>apps.fnd_global.conc_request_id)
      or (p.application_id=200 and p.concurrent_program_name=''APXIIMPT''
          and upper(trim(r.argument2))=c_source
          and (r.phase_code in (''P'',''R'',''I'') or r.argument4=c_batch_name));
  if l_n<>0 then raise_application_error(-20029,''Review prior proof or competing portal import''); end if;
  l_group_id := apps.ap_interface_groups_s.nextval;
  select count(*) into l_n from apps.ap_invoices_interface
   where source=c_source and group_id=to_char(l_group_id);
  if l_n<>0 then raise_application_error(-20026,''Existing interface group''); end if;
  l_inv_id   := apps.ap_invoices_interface_s.nextval;
  l_line_id  := apps.ap_invoice_lines_interface_s.nextval;

  insert into apps.ap_invoices_interface
    (invoice_id, org_id, invoice_num, invoice_type_lookup_code, vendor_id, vendor_site_id,
     invoice_amount, invoice_currency_code, invoice_date, gl_date, terms_id,
     accts_pay_code_combination_id, description, source, group_id, reference_key5,
     created_by, creation_date, last_updated_by, last_update_date)
  values
    (l_inv_id, c_org_id, upper(trim(c_invoice_num)), ''STANDARD'', c_vendor_id, c_vendor_site_id,
     c_amount, ''INR'', c_gl_date, c_gl_date, c_terms_id,
     c_liability_ccid, ''DEV synthetic REFERENCE_KEY5 proof (no payment)'', c_source, to_char(l_group_id), c_web_ref,
     c_ebs_user_id, sysdate, c_ebs_user_id, sysdate);

  insert into apps.ap_invoice_lines_interface
    (invoice_id, invoice_line_id, line_number, line_type_lookup_code, amount, description,
     accounting_date, dist_code_combination_id, org_id,
     created_by, creation_date, last_updated_by, last_update_date)
  values
    (l_inv_id, l_line_id, 1, ''ITEM'', c_amount, ''DEV synthetic proof line (one line)'',
     c_gl_date, c_dist_ccid, c_org_id,
     c_ebs_user_id, sysdate, c_ebs_user_id, sysdate);

  -- Pilot only. Positions 5 and 6 request a hold on every invoice in this group.
  -- OU=105, Source=WEB_INVOICE_PORTAL, explicit Group, Batch, Purge=N, SkipValidation=N.
  l_req_id := apps.fnd_request.submit_request(
    application => ''SQLAP'',
    program     => ''APXIIMPT'',
    argument1   => to_char(c_org_id),
    argument2   => c_source,
    argument3   => to_char(l_group_id),
    argument4   => l_batch_arg,
    argument5   => c_hold_code,
    argument6   => c_hold_reason,
    argument7   => null,
    argument8   => ''N'',
    argument9   => ''N'',
    argument10  => ''N'',
    argument11  => ''N'',
    argument12  => ''1000'',
    argument13  => to_char(apps.fnd_global.user_id),
    argument14  => to_char(l_login_id),
    argument15  => ''N'',
    argument16  => chr(0));

  if nvl(l_req_id, 0) <= 0 then
    rollback;
    raise_application_error(-20015,''APXIIMPT submission failed - '' || apps.fnd_message.get);
  end if;

  -- Log identifiers before commit. If commit is uncertain, reconcile before any action.
  apps.fnd_file.put_line(apps.fnd_file.log,''PENDING COMMIT. Check the following identifiers before any retry.'');
  apps.fnd_file.put_line(apps.fnd_file.log, ''  REQUEST_ID      = '' || l_req_id);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  GROUP_ID        = '' || l_group_id);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  INTERFACE_INV   = '' || l_inv_id);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  INTERFACE_LINE  = '' || l_line_id);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  WEB_REF         = '' || c_web_ref);
  apps.fnd_file.put_line(apps.fnd_file.log, ''  INVOICE_NUM     = '' || upper(trim(c_invoice_num)));
  apps.fnd_file.put_line(apps.fnd_file.log, ''  BATCH_NAME      = '' || l_batch_arg);
  commit;
  retcode:=''0'';
  errbuf:=''APXIIMPT submitted. Reconcile child request ''||l_req_id;
exception when others then
  rollback;
  retcode:=''2'';
  errbuf:=substr(''STOP. Reconcile before retry. ''||sqlerrm,1,220);
end XXBNR_DEV_AP_PROOF;';
  select count(*) into n from user_objects where object_name='XXBNR_DEV_AP_PROOF'
   and object_type='PROCEDURE' and status='VALID' and edition_name='V_20261229_1141';
  if n<>1 then raise_application_error(-20167,'Invalid proof. Inspect 47 B'); end if;
  dbms_output.put_line('Compiled only. Verify with 85 before registration.');
end;

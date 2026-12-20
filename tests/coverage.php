<?php
declare(strict_types=1);
use LivesportScraper\CsvStore;
use LivesportScraper\FeedParser;
require __DIR__.'/../src/FeedParser.php';
require __DIR__.'/../src/CsvStore.php';
function check(bool $ok,string $what):void {if (!$ok) throw new RuntimeException($what);}
$fixtures=[
 ['football',1,2,'H1:0-1;H2:1-1'],['handball',31,27,'1st Half:16-13;2nd Half:15-14'],
 ['ice_hockey',2,1,'P1:1-0;P2:0-1;P3:1-0'],['tennis',2,1,'Set 1:6-4;Set 2:4-6;Set 3:6-3'],
 ['volleyball',3,1,'S1:25-18;S2:20-25;S3:25-19;S4:25-22'],['basketball',80,75,'Q1:20-20;Q2:20-15;Q3:20-20;Q4:20-20'],
];
foreach ($fixtures as [$sport,$h,$a,$periods]) {
    $r=['sport'=>$sport,'status'=>'finished','reg_home_score'=>$h,'reg_away_score'=>$a,'score_periods'=>$periods];
    $incomplete=explode(';',$periods)[0];
    check(FeedParser::completePeriodBreakdown($r),$sport.' complete periods');
    check(!FeedParser::completePeriodBreakdown(array_replace($r,['score_periods'=>$incomplete])),$sport.' rejects missing periods');
    check(FeedParser::preferPeriodBreakdown($r,$incomplete)===$periods,$sport.' retains complete periods');
    check(FeedParser::preferPeriodBreakdown(array_replace($r,['score_periods'=>$incomplete]),$periods)===$periods,$sport.' accepts complete replacement');
}
$m=new ReflectionMethod(FeedParser::class,'extractListPeriods');
check($m->invoke(null,['BA'=>'20','BB'=>'19','BE'=>'14','BF'=>'15'],'basketball')==='Q1:20-19;Q3:14-15','missing quarter must not shift position');
check(FeedParser::hasFootballCorners(['stats_json'=>'{"Match":{"Corner kicks":["0","4"]}}']),'measured zero');
check(!FeedParser::hasFootballCorners(['stats_json'=>'{"_meta":{"incidents_count":4}}']),'metadata is not corner data');
check(!FeedParser::hasStructuredStats(['stats_json'=>'{"Match":{"Shots":["—","2"]}}']),'placeholder is not data');
check(!FeedParser::hasStructuredStats(['stats_json'=>'{"Match":{"Shots":["0","2"]}}'],true),'match total is not period evidence');
check(FeedParser::hasStructuredStats(['stats_json'=>'{"2nd Period":{"Shots":["0","2"]}}'],true),'period with measured scores');
$m=new ReflectionMethod(CsvStore::class,'preserveMarketFields');
$id=['match_id'=>'fixture','sport'=>'football','start_utc'=>'2026-12-01 15:00:00','home_team'=>'Home','away_team'=>'Away','status'=>'finished','home_score'=>'0','away_score'=>'1'];
$new=$id+['stats_json'=>'{"Match":{"Corner kicks":["0","7"],"Shots":["2",""]}}'];
$old=$id+['stats_json'=>'{"Match":{"Corner kicks":["0","6"],"Shots":["4","5"]},"1st Half":{"Shots":["2","3"]}}','details_fetched'=>'1'];
$got=json_decode($m->invoke(null,$new,$old)['stats_json'],true,512,JSON_THROW_ON_ERROR);
check($got['Match']['Corner kicks']===['0','7'],'do not replace complete newer statistic');
check($got['Match']['Shots']===['4','5']&&$got['1st Half']['Shots']===['2','3'],'preserve previous complete pairs');
$other=array_replace($new,['away_team'=>'Other']);
check($m->invoke(null,$other,$old)['stats_json']===$other['stats_json'],'different team must not merge');
echo "LiveSport CSV fixtures passed\n";

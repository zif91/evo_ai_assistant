<?php
use EvolutionCMS\AiAssistant\Services\{DocumentExtractor,DocumentService,GoogleDocumentImporter};
use EvolutionCMS\AiAssistant\Models\Job;

function documentFixture(string $path, string $xml, array $extra=[]): void {
    $z=new ZipArchive();$z->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE);$z->addFromString('word/document.xml',$xml);
    foreach($extra as $name=>$text)$z->addFromString($name,$text);$z->close();
}
$documentDir=$testRoot.'/document-fixtures';mkdir($documentDir);
$xml='<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Тестовая статья из Word</w:t></w:r></w:p><w:p><w:r><w:t>Контрольная сумма проекта: ФИКУС-457. Цена набора — 1240 рублей.</w:t></w:r></w:p><w:tbl><w:tr><w:tc><w:p><w:r><w:t>Таблица</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>17 штук</w:t></w:r></w:p></w:tc></w:tr></w:tbl></w:body></w:document>';
$docx=$documentDir.'/article.docx';documentFixture($docx,$xml);
$extractor=new DocumentExtractor();$text=$extractor->extract($docx,'Статья.docx');
check(str_contains($text,'# Тестовая статья') && str_contains($text,'ФИКУС-457') && str_contains($text,'17 штук'), 'DOCX extracts headings, Cyrillic text and table cells');
file_put_contents($documentDir.'/article.txt',"\xEF\xBB\xBFТекст UTF-8");
check($extractor->extract($documentDir.'/article.txt','text.txt')==='Текст UTF-8','UTF-8 BOM removed without corrupting text');
file_put_contents($documentDir.'/article.txt',mb_convert_encoding('Кириллица 1251','Windows-1251','UTF-8'));
check($extractor->extract($documentDir.'/article.txt','text.txt')==='Кириллица 1251','legacy Cyrillic text encoding supported');
file_put_contents($documentDir.'/article.txt',"\xFF\xFE".mb_convert_encoding('Документ UTF16','UTF-16LE','UTF-8'));
check($extractor->extract($documentDir.'/article.txt','text.txt')==='Документ UTF16','UTF-16 text supported');
file_put_contents($documentDir.'/article.html','<html><body><h1>Заголовок</h1><script>danger()</script><style>.secret{}</style><p>Статья</p></body></html>');
$htmlText=$extractor->extract($documentDir.'/article.html','article.html');
check(str_contains($htmlText,'Заголовок') && !str_contains($htmlText,'danger') && !str_contains($htmlText,'secret'),'HTML imports text without scripts and styles');
foreach(['pdf','doc','php'] as $ext){$refused=false;try{$extractor->extract($docx,'test.'.$ext);}catch(RuntimeException $e){$refused=true;}check($refused,'unsupported '.$ext.' rejected explicitly');}
$refused=false;try{$extractor->finish(str_repeat('а',300001));}catch(RuntimeException $e){$refused=true;}check($refused,'large text rejected rather than silently truncated');
$evil=$documentDir.'/evil.docx';documentFixture($evil,'<!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p>&e;</w:p></w:document>');
$refused=false;try{$extractor->extract($evil,'evil.docx');}catch(RuntimeException $e){$refused=true;}check($refused,'DOCX external entities rejected before XML parsing');
documentFixture($evil,$xml,['../escape'=>'bad']);$refused=false;try{$extractor->extract($evil,'evil.docx');}catch(RuntimeException $e){$refused=true;}check($refused,'DOCX traversal entries rejected without extraction');
documentFixture($evil,$xml,['huge.txt'=>str_repeat('x',26214401)]);$refused=false;try{$extractor->extract($evil,'evil.docx');}catch(RuntimeException $e){$refused=true;}check($refused,'compressed DOCX bomb rejected by unpacked size');
documentFixture($evil,'<invalid>');$refused=false;try{$extractor->extract($evil,'evil.docx');}catch(RuntimeException $e){$refused=true;}check($refused,'broken Word XML rejected');
$service=new DocumentService();$document=$service->store(1,'Статья.docx',$text,'upload',filesize($docx));
check(!isset($document['text']) && $document['characters']===mb_strlen($text),'document library exposes metadata rather than full text');
$refused=false;try{$service->owned(2,$document['id']);}catch(RuntimeException $e){$refused=true;}check($refused,'uploaded documents isolated between users');
$refused=false;try{$service->read(1,[],$document['id']);}catch(RuntimeException $e){$refused=true;}check($refused,'LLM cannot read a document not attached to its task');
$chunk=$service->read(1,[$document['id']],$document['id'],0,20);
$next=$service->read(1,[$document['id']],$document['id'],$chunk['next_offset'],20);
check(mb_strlen($chunk['text'])===20 && $chunk['text'].$next['text']===mb_substr($text,0,40),'document chunks use Unicode offsets and support continuation');
$found=$service->search(1,[$document['id']],$document['id'],'фикус-457');
check(count($found['matches'])===1 && str_contains($found['matches'][0]['text'],'1240'),'document search finds source evidence case-insensitively');
$google=new GoogleDocumentImporter();
check($google->canonicalUrl('https://docs.google.com/document/d/1234567890abcdef/edit?usp=sharing')==='https://docs.google.com/document/d/1234567890abcdef/export?format=txt','Google Docs links normalized to text export');
foreach(['http://127.0.0.1/','https://docs.google.com.evil.test/document/d/1234567890abcdef/','https://evil@docs.google.com/document/d/1234567890abcdef/','https://docs.google.com:444/document/d/1234567890abcdef/'] as $bad){$refused=false;try{$google->canonicalUrl($bad);}catch(RuntimeException $e){$refused=true;}check($refused,'Google import rejects noncanonical host, protocol or credentials');}
check(!$google->allowedDownloadUrl('https://127.0.0.1/') && !$google->allowedDownloadUrl('http://docs.google.com/') && !$google->allowedDownloadUrl('https://evil-googleusercontent.com/') && $google->allowedDownloadUrl('https://doc-abc.googleusercontent.com/export'),'Google redirects cannot escape approved HTTPS domains');
$fakeGoogle=new class extends GoogleDocumentImporter {protected function fetch(string $url):string{return 'Общедоступный тестовый документ.';}};
check($fakeGoogle->import('https://docs.google.com/document/d/1234567890abcdef/edit')['text']==='Общедоступный тестовый документ.','Google import returns extracted plain text');
// A complete source-to-CMS workflow, across separate durable steps.
$jobConfig=$articleConfig;$jobConfig['providers']['openai']['api_key']='fixture';$ai=new EvolutionCMS\AiAssistant\Services\AiService($jobConfig);
$tools=[
 ['id'=>'read_source','type'=>'function','function'=>['name'=>'read_document','arguments'=>json_encode(['document_id'=>$document['id']])]],
 ['id'=>'make_article','type'=>'function','function'=>['name'=>'create_resource','arguments'=>json_encode(['pagetitle'=>'Статья из Word','alias'=>'docx-tool-test','parent'=>0,'content'=>'<h2>Источник</h2><p>ФИКУС-457. Цена — 1240 рублей; 17 штук.</p>'])]],
];
Illuminate\Support\Facades\Http::swap(new Illuminate\Http\Client\Factory());
Illuminate\Support\Facades\Http::fake(['*'=>Illuminate\Support\Facades\Http::sequence()
 ->push(['choices'=>[['message'=>['role'=>'assistant','tool_calls'=>[$tools[0]]]]]])
 ->push(['choices'=>[['message'=>['role'=>'assistant','tool_calls'=>[$tools[1]]]]]])
 ->push(['choices'=>[['message'=>['role'=>'assistant','content'=>'Статья создана из DOCX']]]])]);
$state=$ai->beginJob('Создай статью из приложенного документа',['documents'=>[$document]]);$state['document_ids']=[$document['id']];
$job=(new EvolutionCMS\AiAssistant\Services\JobService())->enqueue(1,'document-session',str_repeat('q',24),'Создай статью из DOCX',$state);
$controller=new EvolutionCMS\AiAssistant\Controllers\ApiController();
$prop=new ReflectionProperty($controller,'aiService');$prop->setAccessible(true);$prop->setValue($controller,$ai);
// Use the controller's actual runtime services with the test provider key.
evo()->settings['ai_assistant_api_key']='fixture';
for($i=0;$i<5;$i++)$job=(new EvolutionCMS\AiAssistant\Controllers\ApiController())->processJob(Job::find($job->id));
$created=Illuminate\Support\Facades\DB::table('site_content')->where('alias','docx-tool-test')->first();
check($job->status==='completed' && $created && str_contains($created->content,'ФИКУС-457') && count($job->state['actions'])===2,'durable LLM tools read DOCX source and create actual CMS draft');
$sourceReads=Illuminate\Support\Facades\Http::recorded(fn($r)=>str_contains(json_encode($r['messages'],JSON_UNESCAPED_UNICODE),'Контрольная сумма проекта: ФИКУС-457'));
check(count($sourceReads)>=1 && !$created->published,'provider receives extracted source via tool response, draft stays unpublished');
$upload=new Illuminate\Http\UploadedFile($docx,'real-upload.docx','application/vnd.openxmlformats-officedocument.wordprocessingml.document',null,true);
$request=Illuminate\Http\Request::create('/documents','POST',[],[],['file'=>$upload]);
$response=(new EvolutionCMS\AiAssistant\Controllers\ApiController())->uploadDocument($request);
check($response->getStatusCode()===201 && $response->getData(true)['document']['characters']>0,'multipart upload endpoint extracts real DOCX');
$body=['message'=>'Read documents','request_id'=>str_repeat('z',24),'document_ids'=>[$document['id']]];
$_SESSION['mgrInternalKey']=2;
check((new EvolutionCMS\AiAssistant\Controllers\ApiController())->chat(Illuminate\Http\Request::create('/chat','POST',$body))->getStatusCode()===422,'chat rejects another users attachment IDs');
$_SESSION['mgrInternalKey']=1;
$activeState=$ai->beginJob('Read source');$activeState['document_ids']=[$document['id']];
$active=(new EvolutionCMS\AiAssistant\Services\JobService())->enqueue(1,'session',str_repeat('w',24),'Read source',$activeState);
$refused=false;try{$service->delete(1,$document['id']);}catch(RuntimeException $e){$refused=true;}check($refused,'active worker documents cannot be deleted underneath a task');
(new EvolutionCMS\AiAssistant\Services\JobService())->cancel($active);
$service->delete(1,$document['id']);
check(!Illuminate\Support\Facades\DB::table('ai_assistant_documents')->where('id',$document['id'])->exists(),'owner can delete unused document text');
check(!EvolutionCMS\AiAssistant\Support\ActionPolicy::allowed('read_document',['documents'=>false]),'document tools obey action policy');
// Imported documents must become readable in the next worker process.
$importTool=['id'=>'import_source','type'=>'function','function'=>['name'=>'import_google_document','arguments'=>json_encode(['url'=>'https://docs.google.com/document/d/1234567890abcdef/edit'])]];
$storedImport=null;
$testController=new class extends EvolutionCMS\AiAssistant\Controllers\ApiController {
    protected function googleDocument(string $url): array {
        return (new DocumentService())->store((int)$_SESSION['mgrInternalKey'],'Google fixture','Контент импортированного документа: РОЗА-921.','google_docs',80);
    }
};
Illuminate\Support\Facades\Http::swap(new Illuminate\Http\Client\Factory());
$sequence=Illuminate\Support\Facades\Http::sequence()->push(['choices'=>[['message'=>['role'=>'assistant','tool_calls'=>[$importTool]]]]]);
Illuminate\Support\Facades\Http::fake(['*'=>$sequence]);
$importState=$ai->beginJob('Прочитай Google Docs по моей ссылке');$importState['document_ids']=[];
$importJob=(new EvolutionCMS\AiAssistant\Services\JobService())->enqueue(1,'import-session',str_repeat('i',24),'Read Google Docs',$importState);
$importJob=$testController->processJob($importJob);$importJob=$testController->processJob(Job::find($importJob->id));
$importId=$importJob->state['document_ids'][0]??'';
check($importId!=='' && $service->owned(1,$importId)->source==='google_docs','Google import tool persists attachment scope for the next process');
$readImported=['id'=>'read_imported','type'=>'function','function'=>['name'=>'read_document','arguments'=>json_encode(['document_id'=>$importId])]];
$sequence->push(['choices'=>[['message'=>['role'=>'assistant','tool_calls'=>[$readImported]]]]])->push(['choices'=>[['message'=>['role'=>'assistant','content'=>'Источник прочитан']]]]);
for($i=0;$i<3;$i++)$importJob=(new EvolutionCMS\AiAssistant\Controllers\ApiController())->processJob(Job::find($importJob->id));
check($importJob->status==='completed' && str_contains(json_encode($importJob->state,JSON_UNESCAPED_UNICODE),'РОЗА-921'),'fresh worker reads tool-imported source rather than losing its file IDs');

Illuminate\Support\Facades\DB::table('user_attributes')->where('internalKey',1)->update(['role'=>2]);
check(!EvolutionCMS\AiAssistant\Support\ManagerSecurity::allowed(),'revoked administrator cannot keep document access through a stale session');
Illuminate\Support\Facades\DB::table('user_attributes')->where('internalKey',1)->update(['role'=>1]);

$app['config']->set('ai-assistant.actions.documents',false);
$blockedBody=['message'=>'Read a file','request_id'=>str_repeat('f',24),'document_ids'=>[$importId]];
check((new EvolutionCMS\AiAssistant\Controllers\ApiController())->chat(Illuminate\Http\Request::create('/chat','POST',$blockedBody))->getStatusCode()===403,'disabled documents cannot be smuggled into a chat request');
$app['config']->set('ai-assistant.actions.documents',true);

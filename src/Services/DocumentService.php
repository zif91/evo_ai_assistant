<?php
namespace EvolutionCMS\AiAssistant\Services;

use Illuminate\Support\Facades\DB;

final class DocumentService
{
    public function store(int $user, string $name, string $text, string $source, int $bytes): array
    {
        $lock = JobService::lock('documents-' . $user);
        if (!$lock) throw new \RuntimeException('Другой файл загружается. Повторите запрос.');
        try {
            if (DB::table('ai_assistant_documents')->where('user_id',$user)->count() >= 50) throw new \RuntimeException('В библиотеке уже 50 документов. Удалите ненужные.');
            $name = mb_substr(preg_replace('/[\x00-\x1F\x7F]/u','',basename(str_replace('\\','/',$name))),0,200);
            $text = (new DocumentExtractor())->finish($text);
            $id = bin2hex(random_bytes(24)); $now = date('Y-m-d H:i:s');
            DB::table('ai_assistant_documents')->insert(['id'=>$id,'user_id'=>$user,'name'=>$name ?: 'Документ','source'=>$source,'bytes'=>$bytes,
                'characters'=>mb_strlen($text),'text'=>$text,'created_at'=>$now,'updated_at'=>$now]);
            return $this->metadata($this->owned($user,$id));
        } finally { JobService::unlock($lock); }
    }

    public function owned(int $user, string $id): object
    {
        $row = DB::table('ai_assistant_documents')->where('user_id',$user)->where('id',$id)->first();
        if (!$row) throw new \RuntimeException('Документ не найден или принадлежит другому пользователю.');
        return $row;
    }

    public function metadata(object $row): array
    {
        return array_intersect_key((array)$row,array_flip(['id','name','source','bytes','characters','created_at']));
    }

    public function listing(int $user): array
    {
        return DB::table('ai_assistant_documents')->where('user_id',$user)->orderByDesc('created_at')->get(['id','name','source','bytes','characters','created_at'])
            ->map(fn($r)=>$this->metadata($r))->all();
    }

    public function attached(int $user, array $ids): array
    {
        if (count($ids)>8 || count(array_filter($ids,'is_string'))!==count($ids)) throw new \RuntimeException('Можно прикрепить до 8 документов.');
        $ids = array_values(array_unique($ids));
        if (!$ids) return [];
        foreach ($ids as $id) if (!preg_match('/^[a-f0-9]{48}$/D',$id)) throw new \RuntimeException('Неверный ID документа.');
        $rows = DB::table('ai_assistant_documents')->where('user_id',$user)->whereIn('id',$ids)
            ->get(['id','name','source','bytes','characters','created_at'])->keyBy('id');
        if ($rows->count() !== count($ids)) throw new \RuntimeException('Документ не найден или принадлежит другому пользователю.');
        return array_map(fn($id)=>$this->metadata($rows[$id]),$ids);
    }

    public function read(int $user, array $allowed, string $id, int $offset=0, int $limit=6000): array
    {
        if (!in_array($id,$allowed,true)) throw new \RuntimeException('Документ не прикреплён к этому заданию.');
        $row=$this->owned($user,$id);$offset=max(0,$offset);$limit=max(1,min(12000,$limit));
        $text=mb_substr($row->text,$offset,$limit);
        return ['document'=>$this->metadata($row),'offset'=>$offset,'text'=>$text,
            'next_offset'=>$offset+mb_strlen($text)<$row->characters ? $offset+mb_strlen($text) : null];
    }

    public function search(int $user, array $allowed, string $id, string $query): array
    {
        if (!in_array($id,$allowed,true)) throw new \RuntimeException('Документ не прикреплён к этому заданию.');
        $row=$this->owned($user,$id);$query=trim($query);
        if ($query==='' || mb_strlen($query)>200) throw new \RuntimeException('Поисковая строка должна содержать 1–200 символов.');
        $matches=[];$offset=0;
        while(count($matches)<10 && ($at=mb_stripos($row->text,$query,$offset))!==false) {
            $start=max(0,$at-150);$matches[]=['offset'=>$at,'excerpt_offset'=>$start,'text'=>mb_substr($row->text,$start,500)];
            $offset=$at+mb_strlen($query);
        }
        return ['document'=>$this->metadata($row),'matches'=>$matches];
    }

    public function delete(int $user, string $id): void
    {
        $lock = JobService::lock('enqueue-' . $user);
        if (!$lock) throw new \RuntimeException('Задание отправляется. Повторите удаление позже.');
        try {
            $this->owned($user,$id);
            foreach (\EvolutionCMS\AiAssistant\Models\Job::where('user_id',$user)->whereIn('status',JobService::ACTIVE)->get() as $job) {
                if (in_array($id,$job->state['document_ids']??[],true)) throw new \RuntimeException('Документ используется активным заданием. Сначала завершите или остановите его.');
            }
            DB::table('ai_assistant_documents')->where('user_id',$user)->where('id',$id)->delete();
        } finally { JobService::unlock($lock); }
    }
}

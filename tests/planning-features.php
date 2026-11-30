<?php
declare(strict_types=1);

test('National holidays include Easter Good Friday and Corpus Christi',function():void{
    $dates=national_holidays(2026); same(13,count(array_unique($dates)));
    foreach(['2026-04-03','2026-04-05','2026-06-04','2026-12-01','2026-12-08'] as $date)check(in_array($date,$dates,true));
    check(!special_rate_day('2026-11-04'));check(special_rate_day('2026-11-07'));check(!special_rate_day('2026-02-17'),'Carnival must not become a national holiday');
});
test('Rates split at midnight and preserve legacy single-rate values',function():void{
    $row=['starts_at'=>'2026-11-06 23:00:00','ends_at'=>'2026-11-07 01:00:00','hourly_rate'=>10,'hourly_rate_special'=>20];
    same(30.0,service_rate_amount($row)); same(30.0,service_pocket_value($row));
    $row['hourly_rate_special']=null;same(20.0,service_rate_amount($row));
    $row['starts_at']='2026-12-01 09:00:00';$row['ends_at']='2026-12-01 11:00:00';$row['hourly_rate_special']=20;same(40.0,service_rate_amount($row));
});
test('Birth dates mandatory for carers; birthdays do not mutate profiles',function()use($pdo,$carer,$patient):void{
    rejects(fn()=>profile_extra_values('save_carer',[]));
    rejects(fn()=>profile_extra_values('save_carer',['birth_date'=>'2026-02-30']));
    $pdo->beginTransaction();try{
        $pdo->prepare('UPDATE carers SET birth_date=? WHERE id=?')->execute(['1980-11-04',$carer]);
        $pdo->prepare('UPDATE patients SET birth_date=? WHERE id=?')->execute(['1950-11-04',$patient]);
        $before=snapshot($pdo);same(2,count(profile_birthdays($pdo,'2026-11-04')));same($before,snapshot($pdo));
        same(0,count(profile_birthdays($pdo,'2026-11-05')));
    }finally{$pdo->rollBack();}
});
$featureData=array_replace($base,['starts_at'=>'2032-03-01T09:00','ends_at'=>'2032-03-01T10:00','hourly_rate'=>10,'hourly_rate_special'=>20,'idempotency_key'=>bin2hex(random_bytes(16))]);
test('Three daily slots recur atomically with independent series',function()use($pdo,$featureData):void{
    $data=array_replace($featureData,['extra_times'=>'1','extra_start_2'=>'14:00','extra_end_2'=>'15:00','extra_start_3'=>'20:00','extra_end_3'=>'21:00','recurrence_mode'=>'dates','recurrence_dates'=>['2032-03-02']]);
    $preview=scheduling_preview($pdo,$data);check($preview['valid']);same(6,$preview['count']);
    $result=scheduling_commit($pdo,$data);same(6,$result['created_count']);check(scheduling_commit($pdo,$data)['replayed']);
    $ids=implode(',',$result['service_ids']);same(3,(int)$pdo->query('SELECT COUNT(DISTINCT series_key) FROM services WHERE id IN ('.$ids.')')->fetchColumn());
});
test('Additional daily slots cannot overlap or exceed three via malformed times',function()use($pdo,$featureData):void{
    $data=array_replace($featureData,['starts_at'=>'2032-03-03T09:00','ends_at'=>'2032-03-03T10:00','extra_times'=>'1','extra_start_2'=>'09:30','extra_end_2'=>'11:00']);
    $before=snapshot($pdo);check(!scheduling_preview($pdo,$data)['valid']);same($before,snapshot($pdo));
    $data['extra_start_2']='25:30';check(!scheduling_preview($pdo,$data)['valid']);
});
test('Series editing changes matching hours and preserves other daily slots',function()use($pdo,$featureData):void{
    $id=(int)$pdo->query("SELECT id FROM services WHERE starts_at='2032-03-01 09:00:00'")->fetchColumn();
    $data=array_replace($featureData,['id'=>$id,'starts_at'=>'2032-03-01T10:00','ends_at'=>'2032-03-01T11:00','edit_series'=>'1','idempotency_key'=>bin2hex(random_bytes(16))]);
    same(2,scheduling_preview($pdo,$data)['count']);$result=scheduling_commit($pdo,$data);same(2,$result['updated_count']);
    check(scheduling_commit($pdo,$data)['replayed']);
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM services WHERE starts_at='2032-03-02 10:00:00'")->fetchColumn());
    same(1,(int)$pdo->query("SELECT COUNT(*) FROM services WHERE starts_at='2032-03-02 14:00:00'")->fetchColumn());
});
test('Monthly copy keeps weekday ordinal and rejects duplicate replay with a new key',function()use($pdo):void{
    $data=['planning_mode'=>'copy_month','source_month'=>'2032-03','idempotency_key'=>bin2hex(random_bytes(16))];
    $plan=scheduling_plan($pdo,$data);same(6,count($plan['occurrences']));
    same('2032-04-05',substr($plan['occurrences'][0]['starts_at'],0,10)); // First Monday -> first Monday.
    $result=scheduling_commit($pdo,$data);same(6,$result['created_count']);check(scheduling_commit($pdo,$data)['replayed']);
    $data['idempotency_key']=bin2hex(random_bytes(16));check(!scheduling_preview($pdo,$data)['valid']);
    same(6,(int)$pdo->query("SELECT COUNT(*) FROM services WHERE starts_at>='2032-04-01' AND starts_at<'2032-05-01'")->fetchColumn());
});
test('A missing fifth weekday is reported and requires explicit consent',function()use($pdo,$featureData):void{
    $data=array_replace($featureData,['starts_at'=>'2032-03-29T09:00','ends_at'=>'2032-03-29T10:00','idempotency_key'=>bin2hex(random_bytes(16))]);
    check(scheduling_commit($pdo,$data)['valid']);
    $plan=planning_month($pdo,['source_month'=>'2032-03']);same(1,count($plan['unmatched']));check(!$plan['allow_unmatched']);
});
test('Series conflicts fail as a whole without moving any service',function()use($pdo,$featureData):void{
    $id=(int)$pdo->query("SELECT id FROM services WHERE starts_at='2032-03-01 10:00:00'")->fetchColumn();
    $data=array_replace($featureData,['id'=>$id,'starts_at'=>'2032-03-01T14:00','ends_at'=>'2032-03-01T15:00','edit_series'=>'1','idempotency_key'=>bin2hex(random_bytes(16))]);
    $before=snapshot($pdo);check(!scheduling_commit($pdo,$data)['valid']);same($before,snapshot($pdo));
});
test('Service price snapshots survive changes to profile tariffs',function()use($pdo,$featureData,$patient):void{
    $pdo->beginTransaction();try{
        $pdo->prepare('UPDATE patients SET client_hourly_rate=99,client_special_rate=199 WHERE id=?')->execute([$patient]);
        $row=$pdo->query("SELECT * FROM services WHERE starts_at='2032-03-02 14:00:00'")->fetch();
        same(20.0,(float)$row['client_rate_snapshot']);same(20.0,(float)$row['hourly_rate_special']);
    }finally{$pdo->rollBack();}
});
test('Client sums use the profile tariffs when the service has no snapshot',function():void{
    $client=['client_hourly_rate'=>12.0,'client_special_rate'=>13.0];
    // Tuesday 1h and Saturday 2h, both scheduled before the client had tariffs.
    same(12.0,client_service_amount(['starts_at'=>'2026-11-17 14:00:00','ends_at'=>'2026-11-17 15:00:00','client_rate_snapshot'=>null,'client_special_snapshot'=>null],$client));
    same(26.0,client_service_amount(['starts_at'=>'2026-11-21 10:00:00','ends_at'=>'2026-11-21 12:00:00','client_rate_snapshot'=>null,'client_special_snapshot'=>null],$client));
    // A weekday snapshot with a blank weekend snapshot keeps charging the weekday tariff.
    same(24.0,client_service_amount(['starts_at'=>'2026-11-21 10:00:00','ends_at'=>'2026-11-21 12:00:00','client_rate_snapshot'=>12.0,'client_special_snapshot'=>null],$client));
});
test('Saving the client profile re-prices that client\'s services',function()use($pdo,$patient):void{
    $pdo->beginTransaction();try{
        $pdo->prepare('UPDATE services SET client_rate_snapshot=0, client_special_snapshot=0 WHERE patient_id=?')->execute([$patient]);
        $pdo->prepare('UPDATE patients SET client_hourly_rate=12,client_special_rate=13 WHERE id=?')->execute([$patient]);
        client_sync_service_rates($pdo,$patient);
        $row=$pdo->query("SELECT * FROM services WHERE starts_at='2032-03-02 14:00:00'")->fetch();
        same(12.0,(float)$row['client_rate_snapshot']);same(13.0,(float)$row['client_special_snapshot']);
    }finally{$pdo->rollBack();}
});
test('Suspended or ended clients count as inactive',function():void{
    check(patient_is_active('Ativo')); check(patient_is_active('')); check(patient_is_active(null));
    check(!patient_is_active('Suspenso')); check(!patient_is_active('Terminado'));
});
test('Inactive clients cannot receive new services',function()use($pdo,$featureData,$patient):void{
    $pdo->beginTransaction();try{
        $pdo->prepare("UPDATE patients SET status='Terminado' WHERE id=?")->execute([$patient]);
        rejects(fn()=>scheduling_plan($pdo,array_replace($featureData,['id'=>0,'patient_id'=>$patient])));
    }finally{$pdo->rollBack();}
});
test('Inactivating a client or carer cancels only future scheduled services and reactivating restores access',function()use($pdo,$featureData,$patient):void{
    $pdo->beginTransaction();try{
        check(!patient_is_active('Inativo'));
        $carer=(int)$featureData['carer_id'];
        $insert=$pdo->prepare("INSERT INTO services (patient_id,carer_id,starts_at,ends_at,hourly_rate,status,municipality,created_at,updated_at) VALUES (?,?,?,?,10,?,'Faro',?,?)");
        $insert->execute([$patient,$carer,'2099-01-05 09:00:00','2099-01-05 10:00:00','SCHEDULED',now(),now()]); $future=(int)$pdo->lastInsertId();
        $insert->execute([$patient,$carer,'2001-01-05 09:00:00','2001-01-05 10:00:00','DONE',now(),now()]); $past=(int)$pdo->lastInsertId();
        check(set_entity_active($pdo,'carer',$carer,false)>=1);
        $status=$pdo->prepare('SELECT status FROM services WHERE id=?');
        $status->execute([$future]); same('CANCELLED',$status->fetchColumn());
        $status->execute([$past]); same('DONE',$status->fetchColumn());
        $row=$pdo->prepare('SELECT * FROM carers WHERE id=?'); $row->execute([$carer]); check(!carer_is_active($row->fetch()));
        rejects(fn()=>scheduling_plan($pdo,array_replace($featureData,['id'=>0])));
        same(0,set_entity_active($pdo,'carer',$carer,true));
        $row->execute([$carer]); check(carer_is_active($row->fetch()));
        set_entity_active($pdo,'patient',$patient,false);
        $p=$pdo->prepare('SELECT status FROM patients WHERE id=?'); $p->execute([$patient]); same('Inativo',$p->fetchColumn());
        set_entity_active($pdo,'patient',$patient,true); $p->execute([$patient]); same('Ativo',$p->fetchColumn());
    }finally{$pdo->rollBack();}
});
test('Reassigning a service uses the new client prices',function()use($pdo,$featureData,$patient):void{
    $pdo->beginTransaction();try{
        $other=(int)$pdo->query('SELECT id FROM patients WHERE id!='.(int)$patient.' LIMIT 1')->fetchColumn();
        $pdo->prepare('UPDATE patients SET client_hourly_rate=55,client_special_rate=75 WHERE id=?')->execute([$other]);
        $id=(int)$pdo->query("SELECT id FROM services WHERE starts_at='2032-03-02 14:00:00'")->fetchColumn();
        $plan=scheduling_plan($pdo,array_replace($featureData,['id'=>$id,'patient_id'=>$other,'starts_at'=>'2032-03-02T14:00','ends_at'=>'2032-03-02T15:00']));
        same(55.0,(float)$plan['client_rate_snapshot']);same(75.0,(float)$plan['client_special_snapshot']);
    }finally{$pdo->rollBack();}
});

$pdo->prepare('INSERT INTO carers(name,phone,color_hex,created_at,updated_at) VALUES(?,?,?,?,?)')
    ->execute(['Second fixture carer','000000000','#456789',now(),now()]);
test('An additional carer requires confirmation and a cancelled slot can be reused',function()use($pdo,$featureData,$carer):void{
    $other=(int)$pdo->query('SELECT id FROM carers WHERE id!='.(int)$carer.' LIMIT 1')->fetchColumn();
    $slot=array_replace($featureData,['starts_at'=>'2036-04-01T09:00','ends_at'=>'2036-04-01T10:00','idempotency_key'=>bin2hex(random_bytes(16))]);
    $first=scheduling_commit($pdo,$slot);check($first['valid']);
    $slot['carer_id']=$other;$slot['idempotency_key']=bin2hex(random_bytes(16));
    $warning=scheduling_commit($pdo,$slot);check(!$warning['valid']);same(1,count($warning['shared_visits']));
    $slot['shared_confirmation']=$warning['shared_confirmation'];$second=scheduling_commit($pdo,$slot);check($second['valid']);
    $pdo->prepare("UPDATE services SET status='CANCELLED' WHERE id=?")->execute([$second['service_ids'][0]]);
    $slot['idempotency_key']=bin2hex(random_bytes(16));
    $result=scheduling_commit($pdo,$slot);check($result['valid']);
    same(0,(int)$pdo->query("SELECT COUNT(*) FROM services WHERE id=".(int)$second['service_ids'][0])->fetchColumn());
    $slot['idempotency_key']=bin2hex(random_bytes(16));check(!scheduling_commit($pdo,$slot)['valid']);
});
test('Replacing a carer affects only selected and later series dates',function()use($pdo,$featureData,$carer):void{
    $other=(int)$pdo->query('SELECT id FROM carers WHERE id!='.(int)$carer.' LIMIT 1')->fetchColumn();
    $slot=array_replace($featureData,['starts_at'=>'2036-05-01T09:00','ends_at'=>'2036-05-01T10:00','recurrence_mode'=>'dates','recurrence_dates'=>['2036-05-03','2036-05-05'],'idempotency_key'=>bin2hex(random_bytes(16))]);
    $created=scheduling_commit($pdo,$slot);check($created['valid']);
    $change=array_replace($slot,['id'=>$created['service_ids'][1],'carer_id'=>$other,'starts_at'=>'2036-05-03T09:00','ends_at'=>'2036-05-03T10:00','edit_series'=>'future','recurrence_mode'=>'none','idempotency_key'=>bin2hex(random_bytes(16))]);
    $result=scheduling_commit($pdo,$change);same(2,$result['updated_count']);
    same((int)$carer,(int)$pdo->query('SELECT carer_id FROM services WHERE id='.(int)$created['service_ids'][0])->fetchColumn());
});
test('A service can be scheduled without a carer and assigned later',function()use($pdo,$featureData,$carer):void{
    check(scheduling_unassigned_supported($pdo));
    $slot=array_replace($featureData,['carer_id'=>'','starts_at'=>'2037-02-02T09:00','ends_at'=>'2037-02-02T10:00','recurrence_mode'=>'dates','recurrence_dates'=>['2037-02-04'],'idempotency_key'=>bin2hex(random_bytes(16))]);
    $created=scheduling_commit($pdo,$slot);check($created['valid']);same(2,$created['created_count']);
    $row=$pdo->prepare('SELECT carer_id,status FROM services WHERE id=?');$row->execute([$created['service_ids'][0]]);$saved=$row->fetch();
    same(null,$saved['carer_id']);same('SCHEDULED',$saved['status']);
    // Two unassigned services at the same time are not a carer conflict.
    $again=scheduling_commit($pdo,array_replace($slot,['recurrence_mode'=>'none','recurrence_dates'=>[],'idempotency_key'=>bin2hex(random_bytes(16))]));check($again['valid']);
    same(2,count(planning_series($pdo,$pdo->query('SELECT * FROM services WHERE id='.(int)$created['service_ids'][0])->fetch())));
    $assign=array_replace($slot,['id'=>$created['service_ids'][0],'carer_id'=>(string)$carer,'recurrence_mode'=>'none','edit_series'=>'future','idempotency_key'=>bin2hex(random_bytes(16))]);
    $result=scheduling_commit($pdo,$assign);check($result['valid']);same(2,$result['updated_count']);
    foreach($created['service_ids'] as $id){$row->execute([$id]);same((int)$carer,(int)$row->fetch()['carer_id']);}
    rejects(fn()=>scheduling_plan($pdo,array_replace($slot,['carer_id'=>'abc'])));
    rejects(fn()=>scheduling_plan($pdo,array_replace($slot,['carer_id'=>'999999'])));
});
test('Existing databases are migrated so services may have no carer, keeping every row, id and trigger',function():void{
    $file=sys_get_temp_dir().'/care4all-unassigned-'.bin2hex(random_bytes(4)).'.sqlite';
    try{
        $old=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        $old->exec("PRAGMA foreign_keys=ON;
            CREATE TABLE patients(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL);
            CREATE TABLE carers(id INTEGER PRIMARY KEY AUTOINCREMENT,name TEXT NOT NULL);
            CREATE TABLE services (id INTEGER PRIMARY KEY AUTOINCREMENT, patient_id INTEGER NOT NULL, carer_id INTEGER NOT NULL, starts_at TEXT NOT NULL, ends_at TEXT NOT NULL, hourly_rate REAL NOT NULL, status TEXT NOT NULL DEFAULT 'SCHEDULED' CHECK(status IN ('SCHEDULED','DONE','CANCELLED')), created_at TEXT NOT NULL, updated_at TEXT NOT NULL, UNIQUE(carer_id, starts_at), FOREIGN KEY(patient_id) REFERENCES patients(id) ON DELETE CASCADE, FOREIGN KEY(carer_id) REFERENCES carers(id) ON DELETE CASCADE);
            ALTER TABLE services ADD COLUMN municipality TEXT NULL;
            CREATE INDEX idx_services_calendar ON services(starts_at, ends_at);
            CREATE TRIGGER preserve_carer_history BEFORE DELETE ON carers WHEN EXISTS(SELECT 1 FROM services WHERE carer_id = OLD.id) BEGIN SELECT RAISE(ABORT, 'Associated history must be preserved'); END;
            INSERT INTO patients(name) VALUES('P'); INSERT INTO carers(name) VALUES('C');
            INSERT INTO services(patient_id,carer_id,starts_at,ends_at,hourly_rate,created_at,updated_at,municipality) VALUES(1,1,'2030-01-01 09:00:00','2030-01-01 10:00:00',5,'x','x','Faro'),(1,1,'2030-01-02 09:00:00','2030-01-02 10:00:00',5,'x','x','Lagos'),(1,1,'2030-01-03 09:00:00','2030-01-03 10:00:00',5,'x','x',NULL);
            DELETE FROM services WHERE id=3;");
        check(!scheduling_unassigned_supported($old));
        scheduling_allow_unassigned($old);
        check(scheduling_unassigned_supported($old));
        same([['id'=>1,'municipality'=>'Faro'],['id'=>2,'municipality'=>'Lagos']],$old->query('SELECT id,municipality FROM services ORDER BY id')->fetchAll());
        same(1,(int)$old->query("SELECT COUNT(*) FROM sqlite_master WHERE type='index' AND name='idx_services_calendar'")->fetchColumn());
        same(1,(int)$old->query('PRAGMA foreign_keys')->fetchColumn());
        $old->exec("INSERT INTO services(patient_id,carer_id,starts_at,ends_at,hourly_rate,created_at,updated_at) VALUES(1,NULL,'2030-01-05 09:00:00','2030-01-05 10:00:00',5,'x','x')");
        same(4,(int)$old->lastInsertId()); // id 3 belonged to a deleted service and is not reused
        rejects(fn()=>$old->exec('DELETE FROM carers WHERE id=1')); // history trigger still active
        rejects(fn()=>$old->exec("INSERT INTO services(patient_id,carer_id,starts_at,ends_at,hourly_rate,created_at,updated_at) VALUES(1,77,'2030-01-06 09:00:00','2030-01-06 10:00:00',5,'x','x')")); // foreign key still enforced
        scheduling_allow_unassigned($old); // idempotent
        same(3,(int)$old->query('SELECT COUNT(*) FROM services')->fetchColumn());
        $old=null;
    }finally{foreach(['','-wal','-shm','-journal'] as $s) @unlink($file.$s);}
});

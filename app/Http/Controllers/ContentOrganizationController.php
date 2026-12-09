<?php
namespace App\Http\Controllers;
use App\Models\MediaCollection;use App\Models\MediaFile;use App\Models\MediaFolder;use App\Services\AuditService;use Illuminate\Http\Request;
class ContentOrganizationController extends Controller {
 private function dept(Request $r,?int $requested=null): int {$u=$r->user();if($u->role==='super-admin')return $requested?:($u->department_id?:abort(422,__('messages.access.department_required')));return $u->department_id?:abort(422,__('messages.access.department_required'));}

 /**
  * Answer the caller in the shape it asked for.
  *
  * These three actions began as Inertia form posts and ended in back(), which
  * is a 302. The folder workspace calls them with fetch instead, and fetch
  * follows a redirect with the SAME method - so a rename became PATCH / and a
  * delete became DELETE /, neither of which is a route: 405. The work had
  * already been done, so the screen reported a failure for something that
  * succeeded, every single time. Reported by a user on 28 November 2026.
  */
 private function answer(Request $r,array $payload,string $message){
  if($r->expectsJson())return response()->json($payload+['message'=>$message]);
  return back()->with('success',$message);
 }

 private function folderPayload(MediaFolder $f): array {
  return ['folder'=>['id'=>(int)$f->id,'name'=>$f->name,'parent_id'=>$f->parent_id?(int)$f->parent_id:null,'department_id'=>(int)$f->department_id,'description'=>$f->description]];
 }
 public function folderStore(Request $r,AuditService $a){$d=$r->validate(['name'=>'required|string|max:120','description'=>'nullable|string|max:1000','parent_id'=>'nullable|integer|exists:media_folders,id','department_id'=>'nullable|integer|exists:departments,id']);$dept=$this->dept($r,$d['department_id']??null);if(!empty($d['parent_id']))abort_unless(MediaFolder::whereKey($d['parent_id'])->where('department_id',$dept)->exists(),422,'Parent folder must be in the same department.');
  // A top-level folder is a project root, and the 7 December addendum
  // sets the convention for a new one. Advice by default, because the
  // addendum applies to new roots and renames nothing that exists.
  $naming=app(\App\Services\ProjectNamingService::class);
  $advice=$naming->adviceFor($d['name'],empty($d['parent_id']));
  if($advice&&$naming->mode()==='require')abort(422,$advice);

  $f=MediaFolder::create(['department_id'=>$dept,'parent_id'=>$d['parent_id']??null,'name'=>$d['name'],'description'=>$d['description']??null,'created_by'=>$r->user()->id]);
  $a->log($r,'folder.created',$f,__('messages.folder.created'));
  return $this->answer($r,$this->folderPayload($f)+array_filter(['naming_advice'=>$advice]),__('messages.folder.created'));}
 public function folderUpdate(Request $r,MediaFolder $folder,AuditService $a){abort_unless($r->user()->role==='super-admin'||$folder->department_id===$r->user()->department_id,403);$d=$r->validate(['name'=>'sometimes|string|max:120','description'=>'nullable|string|max:1000','parent_id'=>'nullable|integer|exists:media_folders,id','is_active'=>'sometimes|boolean']);if(($d['parent_id']??null)===$folder->id)abort(422,__('messages.folder.own_parent'));if(isset($d['parent_id'])){$p=MediaFolder::find($d['parent_id']);abort_unless(!$p||$p->department_id===$folder->department_id,422,__('messages.folder.parent_mismatch'));for($n=$p;$n;$n=$n->parent)abort_if($n->id===$folder->id,422,__('messages.folder.cycle'));}$folder->update($d);$a->log($r,'folder.updated',$folder,'Folder updated.');return $this->answer($r,$this->folderPayload($folder->fresh()),__('messages.folder.updated'));}
 public function folderDelete(Request $r,MediaFolder $folder,AuditService $a){abort_unless($r->user()->role==='super-admin'||$folder->department_id===$r->user()->department_id,403);$files=$folder->files()->count();$children=$folder->children()->count();abort_if($files||$children,422,__('messages.folder.not_empty_detail',['files'=>$files,'folders'=>$children]));$a->log($r,'folder.deleted',$folder,'Folder deleted.');$parent=$folder->parent_id?(int)$folder->parent_id:null;$folder->delete();
  // The parent travels back so the screen can step up into it instead of
  // standing in a folder that no longer exists.
  return $this->answer($r,['deleted'=>true,'parent_id'=>$parent],__('messages.folder.deleted'));}
 public function collectionStore(Request $r,AuditService $a){$d=$r->validate(['name'=>'required|string|max:120','description'=>'nullable|string|max:1000','department_id'=>'nullable|integer|exists:departments,id']);$c=MediaCollection::create(['department_id'=>$this->dept($r,$d['department_id']??null),'name'=>$d['name'],'description'=>$d['description']??null,'created_by'=>$r->user()->id]);$a->log($r,'collection.created',$c,'Collection created.');return back();}
 public function collectionUpdate(Request $r,MediaCollection $collection,AuditService $a){abort_unless($r->user()->role==='super-admin'||$collection->department_id===$r->user()->department_id,403);$collection->update($r->validate(['name'=>'sometimes|string|max:120','description'=>'nullable|string|max:1000','is_active'=>'sometimes|boolean']));$a->log($r,'collection.updated',$collection,'Collection updated.');return back();}
 public function collectionDelete(Request $r,MediaCollection $collection,AuditService $a){abort_unless($r->user()->role==='super-admin'||$collection->department_id===$r->user()->department_id,403);abort_if($collection->files()->exists(),422,__('messages.folder.collection_has_assets'));$a->log($r,'collection.deleted',$collection,'Collection deleted.');$collection->delete();return back();}
 public function membership(Request $r,MediaCollection $collection,AuditService $a){abort_unless($r->user()->role==='super-admin'||$collection->department_id===$r->user()->department_id,403);$d=$r->validate(['media_ids'=>'required|array|max:500','media_ids.*'=>'integer|exists:media_files,id']);$ids=MediaFile::whereIn('id',$d['media_ids'])->where('department_id',$collection->department_id)->pluck('id');abort_unless($ids->count()===count(array_unique($d['media_ids'])),422,__('messages.folder.collection_department'));$collection->files()->sync($ids->mapWithKeys(fn($id)=>[$id=>['added_by'=>$r->user()->id]])->all());$a->log($r,'collection.membership.updated',$collection,'Collection membership updated.',['count'=>$ids->count()]);return back();}
 public function related(Request $r,MediaFile $mediaFile,AuditService $a){$d=$r->validate(['related_media_ids'=>'required|array|max:100','related_media_ids.*'=>'integer|exists:media_files,id']);$ids=array_values(array_filter(array_unique($d['related_media_ids']),fn($id)=>(int)$id!==$mediaFile->id));$valid=MediaFile::whereIn('id',$ids)->where('department_id',$mediaFile->department_id)->pluck('id')->all();abort_unless(count($valid)===count($ids),422,__('messages.folder.related_department'));\DB::table('media_related_assets')->where('media_file_id',$mediaFile->id)->delete();foreach($valid as $id)\DB::table('media_related_assets')->insert(['media_file_id'=>$mediaFile->id,'related_media_file_id'=>$id,'relation_type'=>'related','created_by'=>$r->user()->id,'created_at'=>now(),'updated_at'=>now()]);$a->log($r,'media.related.updated',$mediaFile,'Related assets updated.',['count'=>count($valid)]);return back();}
}

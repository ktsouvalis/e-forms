<?php

namespace App\Http\Controllers;

use Exception;
use DOMDocument;
use App\Models\School;
use App\Models\Teacher;
use App\Models\Filecollect;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use App\Models\FilecollectStakeholder;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use App\Mail\FilecollectPersonalMessage;
use Illuminate\Support\Facades\Response;
use App\Http\Controllers\FilesController;
use Illuminate\Support\Facades\Validator;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;

class FilecollectController extends Controller
{
    //
    public function __construct(){
        $this->middleware('auth')->only(['index','store']);
    }

    public function index(){
        return view('filecollects.index');
    }

    public function edit(Filecollect $filecollect){
        $this->authorize('view', $filecollect);
        return view('filecollects.edit', [
            'filecollect' => $filecollect
        ]);
    }

    public function show(Filecollect $filecollect){
        //Check first if a user is logged in as a school or teacher
        if(session('impersonator_guard') == 'web'){
            $user = Auth::user();
            $target = session('impersonation_guard');
            return view('filecollects.'.$target.'-filecollect', ['filecollect' => $filecollect]);
        }
        
        if(Auth::guard('teacher')->check()){
            $stakeholder = $filecollect->stakeholders->where('stakeholder_id', Auth::guard('teacher')->id())->where('stakeholder_type', 'App\Models\Teacher')->first();
            if(!$stakeholder or !$filecollect->visible){
                abort(403);
            }
            return view('filecollects.teacher-filecollect', ['filecollect' => $filecollect]);
        }
        else if(Auth::guard('school')->check()){
            $stakeholder = $filecollect->stakeholders->where('stakeholder_id', Auth::guard('school')->id())->where('stakeholder_type', 'App\Models\School')->first();
            if(!$stakeholder or !$filecollect->visible){
                abort(403);
            }
            return view('filecollects.school-filecollect', ['filecollect' => $filecollect]);
        }
        else{
            abort(403);
        }
    }

    public function store(Request $request)
    {
        $filecollect_table = $this->validate_and_prepare($request);
        $result = $this->create_filecollect($filecollect_table);
        if($result->getStatusCode() == 200){
            $filecollect = Filecollect::find($result->getData()->filecollect);
            Log::channel('user_memorable_actions')->info(Auth::user()->username." insert_filecollect ".$filecollect->name);
            return redirect(url("/filecollects/$filecollect->id/edit"))->with('success', 'Η συλλογή αρχείων δημιουργήθηκε με επιτυχία. Μπορείτε να προσθέσετε ενδιαφερόμενους στη συνέχεια. Μην ξεχάσετε να "ανοίξετε" την υποβολή!'); 
        }
        else{
            Log::channel('throwable_db')->error(Auth::user()->username." insert_filecollect: ".$e->getMessage());
            return redirect(url('/filecollects'))->with('failure', 'Κάποιο πρόβλημα προέκυψε (throwable_db). Η Συλλογή Αρχείων δε δημιουργήθηκε.');
        }
    }

    public function update_admin_file(Request $request, Filecollect $filecollect, $type){
        if($type=='base'){
            $file = $request->file('base_file');
            $msg = "Η εγκύκλιος";
        }
        else{
            $file = $request->file('template_file');
            $msg = "Το πρότυπο";
        }
        $upload_result = $this->upload_file($file, $filecollect->id);
        if(isset($upload_result->getData()->success)){
            if($type=='base')
                $filecollect->base_file = $file->getClientOriginalName();
            else
                $filecollect->template_file = $file->getClientOriginalName();
            $filecollect->save();
        }
        else{
            Log::channel('files')->error(Auth::user()->username." filecollect $filecollect->id update $type: ".$e->getMessage());
            return back()->with('failure', 'Κάποιο πρόβλημα προέκυψε (files). Ενημερώστε τον διαχειριστή του συστήματος.');
        }
        Log::channel('files')->info(Auth::user()->username." filecollect $filecollect->id update $type success");
        
        if($type == 'template' && $filecollect->template_mode == 'prefilled'){
            try{
                $res = $this->split_prefilled_template($filecollect);
            }
            catch(\Throwable $e){
                Log::channel('files')->error(Auth::user()->username." filecollect $filecollect->id split template: ".$e->getMessage());
                return back()->with('failure', $e->getMessage());
            }
            return back()->with('success', $msg.' ενημερώθηκε. Δημιουργήθηκαν '.$res['files'].' αρχεία σχολείων (στήλη κωδικού: '.$res['column'].', γραμμές επικεφαλίδας: '.$res['headers'].'). Παραλείφθηκαν '.$res['skipped'].' κωδικοί που δεν υπάρχουν στη βάση.');
        }
        return back()->with('success', $msg.' ενημερώθηκε');
    }

    private function upload_file($file, $filecollect_id){//app_use
        $error=false;
        $directory = 'file_collects/'.$filecollect_id;
        // store  file
        $fileHandler = new FilesController();
        $upload  = $fileHandler->upload_file($directory, $file, 'local');
        if($upload->getStatusCode() == 500){
            $error=true;
        }
        if(!$error)
            return response()->json([
                'success' => "File uploaded"
            ]);
        else
            return response()->json([
                'error' => "Files not uploaded"
            ]);
    }

    private function split_prefilled_template(Filecollect $filecollect){
        set_time_limit(0);
        $path = storage_path("app/file_collects/$filecollect->id/".$filecollect->template_file);
        if(strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'xlsx')
            throw new Exception('Στο προσυμπληρωμένο πρότυπο πρέπει να ανεβάσετε αρχείο .xlsx');

        $spreadsheet = IOFactory::createReader('Xlsx')->load($path);
        $sheet = $spreadsheet->getActiveSheet();
        $rows = $sheet->toArray(null, true, false, false);

        // 1. στήλες με 7ψήφιους κωδικούς
        $candidates = [];
        foreach($rows as $r => $row){
            foreach($row as $c => $val){
                $val = trim((string)$val);
                if(preg_match('/^\d{7}$/', $val)) $candidates[$c][] = $val;
            }
        }
        if(!$candidates)
            throw new Exception('Δεν βρέθηκε στήλη με 7ψήφιους κωδικούς σχολείων.');

        // 2. επιλογή στήλης
        $best = null; $bestScore = [-1, -1];
        foreach($candidates as $c => $codes){
            $score = [School::whereIn('code', array_unique($codes))->count(), count($codes)];
            if($score > $bestScore){ $bestScore = $score; $best = $c; }
        }

        // 3. κωδικοί που υπάρχουν στη βάση
        $allCodes = [];
        foreach($rows as $row){
            $code = trim((string)($row[$best] ?? ''));
            if(preg_match('/^\d{7}$/', $code)) $allCodes[$code] = true;
        }
        $known = array_flip(
            School::whereIn('code', array_keys($allCodes))->pluck('code')->map(fn($c) => (string)$c)->all()
        );

        // 4. πρώτη γραμμή δεδομένων: πρώτη γραμμή με 7ψήφιο κωδικό που
        //    ακολουθείται κι από άλλη γραμμή με 7ψήφιο κωδικό (αποφεύγει μεμονωμένες
        //    τιμές μέσα στις επικεφαλίδες, π.χ. αρίθμηση στηλών)
        // $isCode = function($r) use ($rows, $best){
        //     return isset($rows[$r]) && preg_match('/^\d{7}$/', trim((string)($rows[$r][$best] ?? '')));
        // };
        // $firstDataRow = null;
        // foreach($rows as $r => $row){
        //     if($isCode($r) && ($isCode($r + 1) || !isset($rows[$r + 1]))){
        //         $firstDataRow = $r + 1;
        //         break;
        //     }
        // }
        // if($firstDataRow === null)
        //     throw new Exception('Δεν εντοπίστηκε η αρχή του πίνακα δεδομένων.');
        // $headerEnd = $firstDataRow - 1;

        ////////////////////////////////////////////////////////////////////////////////////////////////
        //////    Hardcoded αντικατάσταση βήματος 4 για εντοπισμό επικεφαλίδων ///////////////////////
        ///////////////////////////////////////////////////////////////////////////////////////////////
        // 4. γραμμές επικεφαλίδας (σταθερός αριθμός)
        $headerEnd = 3;
        // 5. ομαδοποίηση γραμμών δεδομένων
        $groups = [];
        $skipped = [];
        foreach($rows as $r => $row){
            if($r + 1 <= $headerEnd) continue;
            $code = trim((string)($row[$best] ?? ''));
            if(!preg_match('/^\d{7}$/', $code)) continue;
            if(isset($known[$code])) $groups[$code][] = $r + 1;
            else $skipped[$code] = true;
        }

        if(!$groups)
            throw new Exception('Κανένας από τους κωδικούς του αρχείου δεν υπάρχει στη βάση σχολείων.');    

        // 6. φάκελος
        $dir = storage_path("app/file_collects/$filecollect->id/prefilled");
        if(is_dir($dir)) array_map('unlink', glob("$dir/*.xlsx"));
        else mkdir($dir, 0775, true);

        $maxCol = Coordinate::columnIndexFromString($sheet->getHighestColumn());
        $mergeCells = array_values($sheet->getMergeCells());

        // 7. νέο καθαρό αρχείο ανά σχολείο
        foreach($groups as $code => $rowNums){
            $new = new Spreadsheet();
            $ns = $new->getActiveSheet();
            $ns->setTitle($sheet->getTitle());

            // πλάτη στηλών
            for($c = 1; $c <= $maxCol; $c++){
                $col = Coordinate::stringFromColumnIndex($c);
                $dim = $sheet->getColumnDimension($col);
                if($dim->getWidth() > 0) $ns->getColumnDimension($col)->setWidth($dim->getWidth());
                $ns->getColumnDimension($col)->setVisible($dim->getVisible());
            }

            // αντιστοίχιση γραμμών: αρχική => νέα
            $map = [];
            for($r = 1; $r <= $headerEnd; $r++) $map[$r] = $r;
            $t = $headerEnd + 1;
            foreach($rowNums as $r) $map[$r] = $t++;

            // τιμές, μορφοποίηση, ύψη γραμμών
            foreach($map as $srcRow => $dstRow){
                $h = $sheet->getRowDimension($srcRow)->getRowHeight();
                if($h > 0) $ns->getRowDimension($dstRow)->setRowHeight($h);
                for($c = 1; $c <= $maxCol; $c++){
                    $colL = Coordinate::stringFromColumnIndex($c);
                    $srcCoord = $colL.$srcRow;
                    $dstCoord = $colL.$dstRow;
                    $val = $rows[$srcRow - 1][$c - 1] ?? null;
                    if($val !== null && $val !== '') $ns->setCellValue($dstCoord, $val);
                    $ns->getStyle($dstCoord)->applyFromArray($sheet->getStyle($srcCoord)->exportArray());
                }
            }

            // συγχωνεύσεις (επικεφαλίδες και γραμμή σχολείου)
            foreach($mergeCells as $range){
                [[$c1, $r1], [$c2, $r2]] = Coordinate::rangeBoundaries($range);
                if($r2 <= $headerEnd){
                    $ns->mergeCells($range);
                }
                elseif($r1 == $r2 && isset($map[$r1])){
                    $ns->mergeCells(Coordinate::stringFromColumnIndex($c1).$map[$r1].':'.Coordinate::stringFromColumnIndex($c2).$map[$r1]);
                }
            }

            // προβολή
            if($headerEnd > 0) $ns->freezePane('A'.($headerEnd + 1));
            $ns->setSelectedCells('A1');

            (new Xlsx($new))->save("$dir/$code.xlsx");
            $new->disconnectWorksheets();
            unset($new, $ns);
            gc_collect_cycles();
        }
        $spreadsheet->disconnectWorksheets();

        return [
            'files' => count($groups),
            'column' => Coordinate::stringFromColumnIndex($best + 1),
            'headers' => $headerEnd,
            'skipped' => count($skipped),
        ];
    }

    public function download_prefilled(Filecollect $filecollect, $code = null){
        if(Auth::guard('school')->check()){
            // σχολείο (και impersonation): μόνο το δικό του αρχείο
            $school = Auth::guard('school')->user();
            $stake = $filecollect->stakeholders
                ->where('stakeholder_id', $school->id)
                ->where('stakeholder_type', 'App\Models\School')->first();
            if(!$stake || !$filecollect->visible) abort(403);
            $code = $school->code;
        }
        elseif(Auth::check()){
            // διαχειριστής: οποιοδήποτε σχολείο της συλλογής του
            $this->authorize('view', $filecollect);
        }
        else abort(403);

        if($filecollect->template_mode !== 'prefilled' || !preg_match('/^\d{7}$/', (string)$code))
            abort(404);

        $file = "file_collects/$filecollect->id/prefilled/$code.xlsx";
        if(!Storage::disk('local')->exists($file))
            return back()->with('failure', 'Δεν υπάρχει προσυμπληρωμένο αρχείο για αυτό το σχολείο. Επικοινωνήστε με τον διαχειριστή.');

        while(ob_get_level()) ob_end_clean();
        return Storage::disk('local')->download($file, "$code.xlsx");
    }

    public function delete_admin_file(Filecollect $filecollect, $type){
        $typefile = $type."_file";
        $filename = $filecollect->$typefile;
        $directory = "file_collects/$filecollect->id";
        $fileHandler = new FilesController();
        $delete = $fileHandler->delete_file($directory, $filename, 'local');
        if($delete->getStatusCode() == 200){
            $filecollect->$typefile = null;
            $filecollect->save();
            Log::channel('files')->info(Auth::user()->username." filecollect $filecollect->id delete $type success");
            if($type == 'template'){
                $d = storage_path("app/file_collects/$filecollect->id/prefilled");
                if(is_dir($d)){ array_map('unlink', glob("$d/*")); rmdir($d); }
            }
            return back()->with('success', 'Το αρχείο διαγράφηκε');
        }
        else{
            Log::channel('files')->error(Auth::user()->username." filecollect $filecollect->id delete $type: ".$e->getMessage());
            return back()->with('failure', 'Κάποιο πρόβλημα προέκυψε (files). Ενημερώστε τον διαχειριστή του συστήματος.');
        }
    }

    public function update_comment(Request $request, Filecollect $filecollect){
        $validator = Validator::make($request->all(), [
            'comment' => 'max:5000',
        ]);
        if($validator->fails()){
            return back()->with('warning', 'Το σχόλιό σας ξεπερνάει το όριο των 5000 χαρακτήρων');
        }
        $comment= $request->input('comment');
        $sanitizedComment = strip_tags($comment, '<p><a><b><i><u><ul><ol><li>'); //allow only these tags
        
        // Load the HTML string into a DOMDocument object
        $dom = new DOMDocument();
        @$dom->loadHTML(mb_convert_encoding($sanitizedComment, 'HTML-ENTITIES', 'UTF-8'), LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        
        // Find all <a> elements and add the 'no-spinner' class
        foreach ($dom->getElementsByTagName('a') as $link) {
            $existingClasses = $link->getAttribute('class');
            $link->setAttribute('class', trim($existingClasses . ' no-spinner'));
        }
    
        // Save the modified HTML back to a string
        $sanitizedComment = $dom->saveHTML();

        $filecollect->comment = $sanitizedComment;
        $filecollect->save();
        Log::channel('user_memorable_actions')->info(Auth::user()->username." updated filecollect $filecollect->id comment");
        return back()->with('success', 'Το σχόλιο αποθηκεύτηκε');    
    }

    private function validate_and_prepare(Request $request){ //page use
        if($request->user()->can('chooseDepartment', Filecollect::class)){
            $department_id = $request->input('department');
        }
        else{
            $department_id = $request->user()->department->id;
        }

        $table = array();
        $table['name'] = $request->all()['filecollect_name'];
        $table['department_id'] = $department_id;
        $table['fileMime'] = 'nothing';
        $table['visible'] = 0;
        $table['accepts'] = 0;
        $table['fileMime'] = json_encode(array('pdf'=>0, 'docx'=>0, 'xlsx'=>0));
        $table['no_of_files'] = 0;
        return $table;
    }

    private function create_filecollect($table){ //app use
        try{
            $filecollect = Filecollect::create($table);
        }
        catch(Throwable $e){
            return response()->json([
                'error' => 'Filecollect creation failed'
            ], 500);
        }
        return response()->json([
            'success' => 'Filecollect created successfully',
            'filecollect' => $filecollect->id
        ], 200);
    }

    public function update(Filecollect $filecollect, Request $request){
        $this->authorize('view', $filecollect);
        $incomingFields = $request->all();
        if($incomingFields['no_of_pdf_files']+ $incomingFields['no_of_docx_files']+ $incomingFields['no_of_xlsx_files']>5)
            return back()->with('failure', 'Ο αριθμός των αρχείων προς υποβολή δεν πρέπει να ξεπερνάει το 5');
        $filecollect->fileMime = json_encode(array('pdf'=>$incomingFields['no_of_pdf_files'], 'docx'=>$incomingFields['no_of_docx_files'], 'xlsx'=>$incomingFields['no_of_xlsx_files']));
        $filecollect->name = $incomingFields['name'];
        $filecollect->closes_at = $incomingFields['closes_at'];
        $filecollect->template_mode = in_array($request->input('template_mode'), ['blank', 'prefilled'])
        ? $request->input('template_mode')
        : 'blank';
        $filecollect->no_of_files = $incomingFields['no_of_pdf_files']+ $incomingFields['no_of_docx_files']+ $incomingFields['no_of_xlsx_files'];
        $edited=false;
            
        // check if changes happened to filecollect table
        if($filecollect->isDirty()){
            // if name has changed
            if($filecollect->isDirty('name')){
                $given_name = $incomingFields['name'];

                // if there is already a filecollect with the new given name
                if(Filecollect::where('name', $given_name)->count()){
                    return back()->with('failure',"Υπάρχει ήδη συλλογή αρχείων με όνομα $given_name.");
                } 
            } 
            $filecollect->save();
            $edited = true;
        }
        Log::channel('user_memorable_actions')->info(Auth::user()." updated filecollect $filecollect->id basic info");
        return back()->with('success',"Επιτυχής αποθήκευση των στοιχείων της Συλλογής $filecollect->name");
    }

    public function change_status(Request $request, Filecollect $filecollect){
        if($request->all()['asks_to'] == 'ch_vis_status'){
            $filecollect->visible = $filecollect->visible==1?0:1; //change visibility based on previous state
            $filecollect->accepts = 0; // reset acceptability
            $filecollect->save();
            Log::channel('user_memorable_actions')->info(Auth::user()->username." changeFilecollectStatus (change visibility) ".$filecollect->name);
        }
        if($request->all()['asks_to'] == 'ch_acc_status'){
            $filecollect->accepts = $filecollect->accepts==1?0:1; // change acceptability based on previous state
            $filecollect->save();
            Log::channel('user_memorable_actions')->info(Auth::user()->username." changeFilecollectStatus (change acceptability) ".$filecollect->name);
        }
        return back()->with('success', 'H κατάσταση της εφαρμογής άλλαξε επιτυχώς');
    }

    public function upload_stake_file(Request $request, Filecollect $filecollect){
        if($filecollect->visible and $filecollect->accepts){
            $record_to_update=null;
            //identify stakeholder
            if(Auth::guard('school')->check()){
                $record_to_update = Auth::guard('school')->user()->filecollects->where('filecollect_id', $filecollect->id)->first();
                $identifier = Auth::guard('school')->user()->code;
            }
            else if(Auth::guard('teacher')->check()){
                $record_to_update = Auth::guard('teacher')->user()->filecollects->where('filecollect_id', $filecollect->id)->first(); 
                $identifier = Auth::guard('teacher')->user()->afm;   
            }
        
            if(!$record_to_update){
                abort(403);
            }
            else{
                //validate the input file
                $pdf = json_decode($filecollect->fileMime, true)['pdf'];
                $docx = json_decode($filecollect->fileMime, true)['docx'];
                $xlsx = json_decode($filecollect->fileMime, true)['xlsx'];
                
                $types_and_mimes = [['type'=>'pdf', 'mime'=>'application/pdf'], ['type'=>'docx', 'mime'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document'] , ['type'=>'xlsx', 'mime'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet, application/vnd.ms-excel']];
                foreach($types_and_mimes as $type_and_mime){
                    $t = $type_and_mime['type'];
                    $m = $type_and_mime['mime'];
                    if($$t){
                        for ($i = 1; $i<=$$t; $i++) {
                            $rule["the_file_".$t.$i] = "file|required|max:3000|mimetypes:".$m;
                        }
                        //$validator = Validator::make($request->all(), $rule);
                        // if($validator->fails()){ 
                        //  //   dd($validator->errors());
                        //     return back()->with('failure', $validator->errors()->first());
                        // }
                    }
                }
                
                $types = ['pdf', 'docx', 'xlsx'];
                $files_array_for_db =[];
                $index = 1;
                foreach($types as $type){
                    $orginalFilenamesArray = []; //an array to check if the file already exists
                    for($i = 1; $i <= $$type; $i++ ){
                        $file = $request->file("the_file_$type".$i);
                        $originalFilename = $file->getClientOriginalName();

                        // check if the file already exists
                        if(in_array($originalFilename, $orginalFilenamesArray))
                            return back()->with('failure', 'Το αρχείο '.$originalFilename.' υπάρχει ήδη');

                        $orginalFilenamesArray[] = $originalFilename; //add the filename to the array for later check

                        $extension = $file->getClientOriginalExtension();
                        $filename = $identifier . "_filecollect" . $filecollect->id . "(". $i . ")" . "." . $extension;
                        try {
                            $path = $file->storeAs("file_collects/$filecollect->id", $filename);
                        } catch (\Exception $e) {
                            Log::channel('files')->error($identifier . ' '. $originalFilename. ' failure to upload file for filecollect ' . $filecollect->id . ' ' . $e->getMessage());
                            continue;
                        }
                        $files_array_for_db[] = [
                            'index' => $index++,
                            'filename' => $filename,
                            'original_filename' => $originalFilename,
                        ];
                        Log::channel('files')->info($identifier . ' '. $originalFilename. ' success to upload file for filecollect ' . $filecollect->id);
                    }
                }
                //prepare the record to update and save it
                $record_to_update->file = json_encode($files_array_for_db, JSON_UNESCAPED_UNICODE);
                $record_to_update->uploaded_at = Carbon::now();
                $record_to_update->checked = false;
                try{
                    $record_to_update->save();
                }
                catch(Exception $e){
                    Log::channel('throwable_db')->error($identifier.' failure to update database for filecollect '. $filecollect->id.' '.$e->getMessage()); 
                    return back()->with('failure', 'Η ενέργεια απέτυχε (throwable_db). Επικοινωνήστε με τον διαχειριστή του συστήματος');  
                }
                return back()->with('success', 'Η ενέργεια ολοκληρώθηκε!');  
            }
        }
        else
            abort('403');
    }

    public function download_stake_file(Request $request, FilecollectStakeholder $old_data, $filename){
        if(get_class($old_data->stakeholder) == 'App\Models\School')
            $identifier = $old_data->stakeholder->code;
        else if(get_class($old_data->stakeholder) == 'App\Models\Teacher')
            $identifier = $old_data->stakeholder->afm;

        //find the saved filename
        $files = json_decode($old_data->file, true);
        $fileData = array_filter($files, function($file) use ($filename) {
           return $file['original_filename'] == $filename;
        });
        if (!empty($fileData)) {
            $fileData = reset($fileData);
            $file = "file_collects/".$old_data->filecollect->id."/".$fileData['filename'];
        }
        else 
            return back()->with('failure', 'Το αρχείο δεν υπάρχει.');

        if(Storage::disk('local')->exists($file)){
            $response = Storage::disk('local')->download($file, $filename);  
            ob_end_clean();
            try{
                return $response;
            }
            catch(\Exception $e){
                return back()->with('failure', 'Δεν ήταν δυνατή η λήψη του αρχείου, προσπαθήστε ξανά');    
            }
        } 
        else 
            return back()->with('failure', 'Το αρχείο δεν υπάρχει.');
    }
    
    public function check_uncheck(Request $request, FilecollectStakeholder $stakeholder){
        $filecollect = Filecollect::find($stakeholder->filecollect_id);
        if(Auth::user()->department->filecollects->find($filecollect->id)){
            if($request->input('checked')=='true')
                $stakeholder->checked = 1;
            else
                $stakeholder->checked = 0;
            $stakeholder->save();

            return response()->json(['message' => 'Filecollect updated successfully']);
        }
        else abort(403);
    }

    public function destroy(Filecollect $filecollect){
        $this->authorize('view', $filecollect);
        $username = Auth::check() ? Auth::user()->username : "API";
        $error=false;
        // delete database record
        try{
            Filecollect::destroy($filecollect->id);
        }
        catch(\Exception $e){
            Log::channel('throwable_db')->error($username."failed to delete_filecollect: ".$e->getMessage());
            return back()->with('failure', 'Ο διαμοιρασμός αρχείων δεν διαγράφηκε (throwable_db)');
        }
        
        //delete files from disk
        $directoryHandler = new FilesController();
        $directory = 'file_collects/'.$filecollect->id;
        $delete_directory = $directoryHandler->delete_directory($directory, 'local');
        if($delete_directory->getStatusCode() == 500){
            Log::channel('files')->error($username." Filecollect directory $directory failed to delete");
            $error=true;
        }
        else
            Log::channel('files')->info($username." Filecollect directory $directory deleted successfully");
        Log::channel('user_memorable_actions')->info($username." delete_filecollect ".$filecollect->name);
        if(!$error){
            return redirect(url('/filecollects'))->with('success', "Η κοινοποίηση αρχείων $filecollect->name διαγράφηκε");
        }
        else{
            return redirect(url('/filecollects'))->with('warning', "Η κοινοποίηση αρχείων $filecollect->name διαγράφηκε με σφάλματα (files)");
        }
    }

    public function delete_stakeholder_file(FilecollectStakeholder $stakeholder){
        if($stakeholder->filecollect->accepts){
            if(Auth::guard('school')->check()){
                $identifier = Auth::guard('school')->user()->code;
            }
            else if (Auth::guard('teacher')->check()){
                $identifier = Auth::guard('teacher')->user()->afm;
            }

            $directory = "file_collects/$stakeholder->filecollect_id";

            // Find the filename in the JSON string that matches the 'original_filename'
            $files = json_decode($stakeholder->file, true);
            foreach($files as $file){
                // dd($file);
                $fileHandler = New FilesController;
                try{
                    $fileHandler->delete_file($directory, $file['filename'], 'local');
                }
                catch(\Exception $e){
                    Log::channel('files')->error($identifier." failed to delete file from filecollect $stakeholder->filecollect_id ".$e->getMessage());
                    return back()->with('failure', 'Το αρχείο δε διαγράφηκε, προσπαθήστε αργότερα ή επικοινωνήστε με τον διαχειριστή του συστήματος');
                }
            }
            $stakeholder->file = null;
            $stakeholder->checked = false;
            $stakeholder->uploaded_at = null;
            $stakeholder->save();

            Log::channel('files')->info($identifier." successfully deleted file from filecollect $stakeholder->filecollect_id");
            return back()->with('success', 'Τα αρχεία διαγράφηκαν');
        }
        else abort(403);
    }

    public function save_stake_comment(Request $request, FilecollectStakeholder $stakeholder){
        if(Auth::guard('school')->check()){
            $user = Auth::guard('school')->user();
        }
        else if(Auth::guard('teacher')->check()){
            $user = Auth::guard('teacher')->user();
        }
        if($user->filecollects->find($stakeholder->id)){
            $sanitizedComments = strip_tags($request->input('stake_comment'), '<p><a><b><i><u><ul><ol><li>'); //allow only these tags
            $stakeholder->stake_comment = $sanitizedComments;
            if($stakeholder->isDirty('stake_comment'))
                $stakeholder->save();

            return response()->json(['success'=>'comments saved'], 200);
        }
        else abort(403);
    }

    public function download_directory(Request $request, Filecollect $filecollect){
        $directory = 'file_collects/' . $filecollect->id;
        $helper = new FilesController;
        $files = $helper->download_directory_as_zip($directory, ['prefilled']);

        if($files->getStatusCode()=='500'){
            Log::channel('files')->error(Auth::user()->username." failed to download filecollect $filecollect->id: ".json_decode($files->getContent(),true)['error']);
            return back()->with('failure', json_decode($files->getContent(),true)['error'].'. Επικοινωνήστε με τον διαχειριστή. ');
        }

        Log::channel('files')->info(Auth::user()->username." successfully downloaded filecollect $filecollect->id");
        if (ob_get_length()) {
            ob_end_clean();
        }
        return $files;
    }

    public function add_num_of_lines(Request $request, Filecollect $filecollect){
        $validator = Validator::make($request->all(), [
            'lines' => 'integer|min:0|'
        ]);
        if($validator->fails()){
            return back()->with('failure', 'Ο αριθμός γραμμών πρέπει να είναι ακέραιος αριθμός μεγαλύτερος του 0');
        }
        $filecollect->lines_to_extract = $request->input('lines');
        $filecollect->save();

        return back()->with('success', 'Ο αριθμός γραμμών αποθηκεύτηκε');
    }

    private const PREFILLED_HEADER_ROWS = 3;

    private function extract_prefilled_summary(Filecollect $filecollect){
        set_time_limit(0);
        $hdr = self::PREFILLED_HEADER_ROWS;
        $directory = storage_path("app/file_collects/$filecollect->id");
        $templatePath = "$directory/".$filecollect->template_file;
        if(!$filecollect->template_file || !is_file($templatePath))
            return back()->with('failure', 'Δεν βρέθηκε το αρχείο προτύπου.');
 
        // --- πρότυπο: επικεφαλίδες, πλάτη, merges, στυλ ---
        $tplBook = IOFactory::createReader('Xlsx')->load($templatePath);
        $tpl = $tplBook->getActiveSheet();
        $maxCol = Coordinate::columnIndexFromString($tpl->getHighestColumn());
        $lastCol = Coordinate::stringFromColumnIndex($maxCol);
        $norm = fn($v) => trim((string)$v);
        $tplSig = array_map($norm, $tpl->rangeToArray("A{$hdr}:{$lastCol}{$hdr}", null, true, false, false)[0]);
 
        $outBook = new Spreadsheet();
        $out = $outBook->getActiveSheet();
        $out->setTitle($tpl->getTitle());
 
        $dataStyle = [];
        for($c = 1; $c <= $maxCol; $c++){
            $L = Coordinate::stringFromColumnIndex($c);
            $dim = $tpl->getColumnDimension($L);
            if($dim->getWidth() > 0) $out->getColumnDimension($L)->setWidth($dim->getWidth());
            $out->getColumnDimension($L)->setVisible($dim->getVisible());
            for($r = 1; $r <= $hdr; $r++){
                $v = $tpl->getCell($L.$r)->getValue();
                if($v !== null && $v !== '') $out->setCellValue($L.$r, $v);
                $out->getStyle($L.$r)->applyFromArray($tpl->getStyle($L.$r)->exportArray());
            }
            $ds = $tpl->getStyle($L.($hdr + 1))->exportArray(); // στυλ 1ης γραμμής δεδομένων
            unset($ds['fill']);                                  // χωρίς γέμισμα
            if(isset($ds['font'])) unset($ds['font']['color']);  // χωρίς χρώμα γραμματοσειράς
            $dataStyle[$c] = $ds;
        }
        for($r = 1; $r <= $hdr; $r++){
            $h = $tpl->getRowDimension($r)->getRowHeight();
            if($h > 0) $out->getRowDimension($r)->setRowHeight($h);
        }
        foreach($tpl->getMergeCells() as $range){
            [[$c1, $r1], [$c2, $r2]] = Coordinate::rangeBoundaries($range);
            if($r2 <= $hdr) $out->mergeCells($range);
        }
        $out->freezePane('A'.($hdr + 1));
        $tplBook->disconnectWorksheets();
        unset($tplBook, $tpl);
 
        // --- σχολεία της συλλογής, ταξινομημένα κατά κωδικό ---
        $stakes = $filecollect->stakeholders->where('stakeholder_type', 'App\Models\School');
        $schools = School::whereIn('id', $stakes->pluck('stakeholder_id'))->get()->keyBy('id');
        $stakes = $stakes->filter(fn($s) => $schools->has($s->stakeholder_id))
                        ->sortBy(fn($s) => (string)$schools[$s->stakeholder_id]->code);
 
        $outRow = $hdr + 1;
        $log = [];
 
        // ανάγνωση γραμμών δεδομένων από το προσυμπληρωμένο αρχείο του σχολείου
        // (αυτό που δημιούργησε το split_prefilled_template) – fallback για όσα δεν έχουν έγκυρη υποβολή
        $readPrefilled = function($code) use ($directory, $hdr, $lastCol, $filecollect){
            $pf = "$directory/prefilled/$code.xlsx";
            if(!is_file($pf)) return [];
            $rows = [];
            try{
                $reader = IOFactory::createReader('Xlsx');
                $reader->setReadDataOnly(true);
                $book = $reader->load($pf);
                $ws = $book->getActiveSheet();
                $hr = $ws->getHighestDataRow();
                if($hr > $hdr){
                    $data = $ws->rangeToArray('A'.($hdr + 1).":{$lastCol}{$hr}", null, true, false, false);
                    foreach($data as $row){
                        if(array_filter($row, fn($v) => trim((string)$v) !== '')) $rows[] = $row;
                    }
                }
            }
            catch(\Throwable $e){
                Log::channel('files')->error(Auth::user()->username." failed to read prefilled file $pf: ".$e->getMessage());
            }
            finally{
                if(isset($book)) $book->disconnectWorksheets();
                unset($book, $ws, $reader);
                gc_collect_cycles();
            }
            return $rows;
        };
 
        foreach($stakes as $stake){
            $school = $schools[$stake->stakeholder_id];
            $code = (string)$school->code;
            $entry = ['code' => $code, 'name' => $school->name, 'status' => '', 'rows' => '', 'file' => ''];
            $rows = null; // γραμμές που θα μπουν στο συγκεντρωτικό
 
            $files = is_array($stake->file) ? $stake->file : json_decode($stake->file, true);
            if(empty($files) || !is_array($files)){
                $entry['status'] = 'Δεν υπέβαλε';
            }
            elseif(!empty($files[0]['blank'])){
                $entry['status'] = 'Κενή δήλωση (χωρίς αρχείο)';
            }
            else{
                $fname = null;
                foreach($files as $f){
                    $n = $f['filename'] ?? '';
                    if(preg_match('/^'.preg_quote($code, '/').'_filecollect'.$filecollect->id.'\(\d+\)\.xlsx$/i', $n)){ $fname = $n; break; }
                }
                $path = $fname ? "$directory/$fname" : null;
                if(!$path || !is_file($path)){
                    $entry['status'] = 'Δεν βρέθηκε αρχείο xlsx';
                }
                else{
                    $entry['file'] = $fname;
                    try{
                        $reader = IOFactory::createReader('Xlsx');
                        $reader->setReadDataOnly(true);
                        $book = $reader->load($path);
                        $ws = $book->getActiveSheet();
 
                        $sig = array_map($norm, $ws->rangeToArray("A{$hdr}:{$lastCol}{$hdr}", null, true, false, false)[0]);
                        if($sig !== $tplSig || Coordinate::columnIndexFromString($ws->getHighestDataColumn()) > $maxCol){
                            $entry['status'] = 'Άλλαξε η δομή του αρχείου (δεν συμπεριλήφθηκε)';
                        }
                        else{
                            $rows = [];
                            $hr = $ws->getHighestDataRow();
                            if($hr > $hdr){
                                $data = $ws->rangeToArray('A'.($hdr + 1).":{$lastCol}{$hr}", null, true, false, false);
                                foreach($data as $row){
                                    if(array_filter($row, fn($v) => trim((string)$v) !== '')) $rows[] = $row;
                                }
                            }
                            if($rows) $entry['status'] = 'Υπέβαλε';
                            else{
                                $rows[] = array_fill(0, $maxCol, null); // κενός πίνακας -> μία κενή γραμμή
                                $entry['status'] = 'Υπέβαλε κενό πίνακα';
                            }
                        }
                    }
                    catch(\Throwable $e){
                        Log::channel('files')->error(Auth::user()->username." failed to extract file $path: ".$e->getMessage());
                        $entry['status'] = 'Σφάλμα ανάγνωσης αρχείου';
                        $rows = null;
                    }
                    finally{
                        if(isset($book)) $book->disconnectWorksheets();
                        unset($book, $ws, $reader);
                        gc_collect_cycles();
                    }
                }
            }
 
            // χωρίς έγκυρη υποβολή -> περιλαμβάνονται οι προσυμπληρωμένες γραμμές του σχολείου
            if($rows === null){
                $rows = $readPrefilled($code);
                if($rows) $entry['status'] .= ' – προσυμπληρωμένες γραμμές';
                else $entry['status'] .= ' – δεν βρέθηκαν προσυμπληρωμένες γραμμές';
            }
 
            if($rows){
                $first = $outRow;
                foreach($rows as $row){
                    $out->fromArray($row, null, 'A'.$outRow);
                    $outRow++;
                }
                $entry['rows'] = ($first == $outRow - 1) ? (string)$first : $first.'–'.($outRow - 1);
            }
            $log[] = $entry;
        }
 
        // μορφοποίηση δεδομένων (μία φορά ανά στήλη)
        if($outRow > $hdr + 1){
            for($c = 1; $c <= $maxCol; $c++){
                $L = Coordinate::stringFromColumnIndex($c);
                $out->getStyle($L.($hdr + 1).':'.$L.($outRow - 1))->applyFromArray($dataStyle[$c]);
            }
        }
 
        // φύλλο ελέγχου
        $ls = $outBook->createSheet();
        $ls->setTitle('Έλεγχος');
        $ls->fromArray(['Κωδικός', 'Σχολείο', 'Κατάσταση', 'Γραμμές στο συγκεντρωτικό', 'Αρχείο'], null, 'A1');
        $ls->getStyle('A1:E1')->getFont()->setBold(true);
        $i = 2;
        foreach($log as $e){
            $ls->setCellValueExplicit("A$i", $e['code'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $ls->setCellValue("B$i", $e['name']);
            $ls->setCellValue("C$i", $e['status']);
            $ls->setCellValueExplicit("D$i", $e['rows'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $ls->setCellValue("E$i", $e['file']);
            $i++;
        }
        foreach(['A', 'B', 'C', 'D', 'E'] as $L) $ls->getColumnDimension($L)->setAutoSize(true);
 
        $outBook->setActiveSheetIndex(0);
        $newFilePath = "$directory/filecollect".$filecollect->id."_extracted_data.xlsx";
        (new Xlsx($outBook))->save($newFilePath);
        $outBook->disconnectWorksheets();
        unset($outBook, $out, $ls);
        gc_collect_cycles();
        while(ob_get_level()) ob_end_clean();
        return response()->download($newFilePath)->deleteFileAfterSend(true);
    }

    public function extract_xlsx_file(Request $request, Filecollect $filecollect){
        if(($filecollect->template_mode ?? 'blank') === 'prefilled')
            return $this->extract_prefilled_summary($filecollect);

        set_time_limit(0);
        $username = optional(Auth::user())->username ?? 'system';
        $directory = storage_path("app/file_collects/$filecollect->id");
        if(!is_dir($directory)) mkdir($directory, 0775, true);

        $linesToExtract = max(0, (int)$filecollect->lines_to_extract);

        // --- όλοι οι ενδιαφερόμενοι της συλλογής (είτε απάντησαν είτε όχι) ---
        $entries = [];
        foreach($filecollect->stakeholders->load('stakeholder') as $stake){
            $s = $stake->stakeholder;
            if($s instanceof Teacher){
                $entries[] = ['stake' => $stake, 'type' => 'Εκπαιδευτικός', 'id' => $s->afm, 'name' => $s->name.' '.$s->surname];
            }
            else if($s instanceof School){
                $entries[] = ['stake' => $stake, 'type' => 'Σχολείο', 'id' => $s->code, 'name' => $s->name];
            }
            else{
                Log::channel('files')->error("$username filecollect $filecollect->id: stakeholder record $stake->id has no teacher/school, skipped");
            }
        }
        usort($entries, fn($a, $b) => [$a['type'], (string)$a['id']] <=> [$b['type'], (string)$b['id']]);

        $spreadsheetOutput = new Spreadsheet();
        $sheetOutput = $spreadsheetOutput->getActiveSheet();
        $new_sheet_row = 1;
        $log = [];

        foreach($entries as $e){
            $ident = [$e['type'], $e['id'], $e['name']];
            $dataRows = [];
            $fileNames = [];
            $ok = 0;
            $failed = 0;

            $files = $e['stake']->file;
            $files = is_array($files) ? $files : json_decode((string)$files, true);

            if(empty($files) || !is_array($files)){
                $status = 'Δεν υπέβαλε';
            }
            elseif(!empty($files[0]['blank'])){
                $status = 'Κενή δήλωση (χωρίς αρχείο)';
            }
            else{
                foreach($files as $f){
                    $name = basename((string)($f['filename'] ?? ''));
                    if(strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xlsx') continue;
                    $fileNames[] = $name;
                    try{
                        foreach($this->read_xlsx_lines("$directory/$name", $linesToExtract) as $row){
                            $dataRows[] = array_merge($ident, $row);
                        }
                        $ok++;
                    }
                    catch(\Throwable $ex){
                        // το αρχείο δεν ανοίγει -> καταγραφή και συνέχεια με το επόμενο
                        $failed++;
                        Log::channel('files')->error("$username failed to extract file $directory/$name: ".$ex->getMessage());
                    }
                }
                if(!$fileNames)      $status = 'Υπέβαλε, χωρίς αρχείο xlsx';
                elseif(!$failed)     $status = 'Υπέβαλε';
                elseif(!$ok)         $status = 'Σφάλμα ανάγνωσης αρχείου';
                else                 $status = 'Υπέβαλε (σφάλμα ανάγνωσης σε '.$failed.' από '.count($fileNames).' αρχεία)';
            }

            // κάθε ενδιαφερόμενος εμφανίζεται τουλάχιστον μία φορά (με κενά δεδομένα αν δεν υπάρχουν)
            if(!$dataRows) $dataRows[] = $ident;

            $first = $new_sheet_row;
            foreach($dataRows as $row){
                $sheetOutput->fromArray($row, null, "A{$new_sheet_row}");
                $new_sheet_row++;
            }
            $last = $new_sheet_row - 1;

            $log[] = [
                'type'   => $e['type'],
                'id'     => (string)$e['id'],
                'name'   => $e['name'],
                'status' => $status,
                'rows'   => $first == $last ? (string)$first : $first.'–'.$last,
                'file'   => implode(', ', $fileNames),
            ];
        }

        // φύλλο ελέγχου
        $ls = $spreadsheetOutput->createSheet();
        $ls->setTitle('Έλεγχος');
        $ls->fromArray(['Τύπος', 'Κωδικός/ΑΦΜ', 'Όνομα', 'Κατάσταση', 'Γραμμές στο συγκεντρωτικό', 'Αρχείο'], null, 'A1');
        $ls->getStyle('A1:F1')->getFont()->setBold(true);
        $i = 2;
        foreach($log as $l){
            $ls->setCellValue("A$i", $l['type']);
            $ls->setCellValueExplicit("B$i", $l['id'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $ls->setCellValue("C$i", $l['name']);
            $ls->setCellValue("D$i", $l['status']);
            $ls->setCellValueExplicit("E$i", $l['rows'], \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $ls->setCellValue("F$i", $l['file']);
            $i++;
        }
        foreach(['A', 'B', 'C', 'D', 'E', 'F'] as $L) $ls->getColumnDimension($L)->setAutoSize(true);
        $spreadsheetOutput->setActiveSheetIndex(0);

        $newFilePath = "{$directory}/filecollect".$filecollect->id."_extracted_data.xlsx";
        (new Xlsx($spreadsheetOutput))->save($newFilePath);
        $spreadsheetOutput->disconnectWorksheets();
        unset($spreadsheetOutput, $sheetOutput, $ls);
        gc_collect_cycles();
        while(ob_get_level()) ob_end_clean();
        return response()->download($newFilePath)->deleteFileAfterSend(true);
    }

    /**
     * Διαβάζει τις πρώτες $lines γραμμές δεδομένων (από τη γραμμή 2, στήλες A:Z) ενός xlsx.
     * Πετάει exception αν το αρχείο δεν υπάρχει / είναι κατεστραμμένο – ο καλών το πιάνει.
     */
    private function read_xlsx_lines(string $path, int $lines): array{
        if(!is_file($path) || !is_readable($path) || filesize($path) === 0)
            throw new Exception('Το αρχείο δεν υπάρχει ή είναι κενό');

        $reader = IOFactory::createReader('Xlsx');
        if(!$reader->canRead($path))
            throw new Exception('Το αρχείο δεν είναι έγκυρο xlsx');
        $reader->setReadDataOnly(true);

        $book = null;
        try{
            $book = $reader->load($path);
            $ws = $book->getActiveSheet();
            if($lines < 1) return [];
            $rows = [];
            for($row = 2; $row <= $lines + 1; $row++){
                $rows[] = $ws->rangeToArray("A{$row}:Z{$row}")[0];
            }
            return $rows;
        }
        finally{
            if($book) $book->disconnectWorksheets();
            unset($book, $ws, $reader);
            gc_collect_cycles();
        }
    }

    public function send_personal_message(Request $request){
        $stakeholder = FilecollectStakeholder::find($request->input('stakeholder_id'));
        $stakeholder->message_from_admin = $request->input('message');
        $stakeholder->message_from_admin_at = Carbon::now();
        $stakeholder->save();
        Mail::to($stakeholder->stakeholder->mail)->send(new FilecollectPersonalMessage($stakeholder));
        Log::channel('mails')->info(Auth::user()->username. ": Filecollect ".$stakeholder->filecollect->id." FilecollectPersonalMessage try to ".$stakeholder->stakeholder->mail);
        
        return back()->with('success', 'Το μήνυμα εστάλη στην προσωπική καρτέλα του ενδιαφερόμενου. Ο χρήστης ενημερώθηκε και με email.');
    }

    public function download_admin_file(Filecollect $filecollect, $type){
        if($type == 'base'){
            $filename = $filecollect->base_file;
        }
        else if($type=='template'){
            $filename = $filecollect->template_file;
        }
        $file = "file_collects/".$filecollect->id."/".$filename;
        if(Storage::disk('local')->exists($file)){
            $response = Storage::disk('local')->download($file);  
            ob_end_clean();
            try{
                return $response;
            }
            catch(\Exception $e){
                return back()->with('failure', 'Δεν ήταν δυνατή η λήψη του αρχείου, προσπαθήστε ξανά');    
            }
        } 
        else 
            return back()->with('failure', 'Το αρχείο δεν υπάρχει.');  
    }

    public function submit_blank(Request $request, Filecollect $filecollect)
    {
        if (!$filecollect->visible || !$filecollect->accepts) {
            abort(403);
        }

        $record_to_update = null;

        if (Auth::guard('school')->check()) {
            $record_to_update = Auth::guard('school')->user()
                ->filecollects->where('filecollect_id', $filecollect->id)->first();
            $identifier = Auth::guard('school')->user()->code;
        } elseif (Auth::guard('teacher')->check()) {
            $record_to_update = Auth::guard('teacher')->user()
                ->filecollects->where('filecollect_id', $filecollect->id)->first();
            $identifier = Auth::guard('teacher')->user()->afm;
        }

        if (!$record_to_update) {
            abort(403);
        }

        $record_to_update->file = json_encode([['blank' => true]], JSON_UNESCAPED_UNICODE);
        $record_to_update->uploaded_at = Carbon::now();
        $record_to_update->checked = false;

        try {
            $record_to_update->save();
        } catch (Exception $e) {
            Log::channel('throwable_db')->error(
                $identifier . ' blank submission failed for filecollect ' . $filecollect->id . ' ' . $e->getMessage()
            );
            return back()->with('failure', 'Η ενέργεια απέτυχε. Επικοινωνήστε με τον διαχειριστή.');
        }

        Log::channel('files')->info($identifier . ' blank submission for filecollect ' . $filecollect->id);
        return back()->with('success', 'Η δήλωση καταχωρήθηκε επιτυχώς.');
    }
}
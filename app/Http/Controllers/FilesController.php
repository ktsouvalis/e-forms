<?php

namespace App\Http\Controllers;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

class FilesController extends Controller
{
    //
    public function upload_file($directory, $file, $driver, $desiredFilename = null){
        $filename = $file->getClientOriginalName();
        if($desiredFilename){
            if(strpos(substr($desiredFilename, -6), ".")){
                $filename = $desiredFilename;
            } else {
                $extension = $file->extension();
                $filename = $desiredFilename.$extension;
            }
        }

        // Auto-compress PDFs larger than 2MB
        $compressedPath = null;
        if($file->getClientMimeType() === 'application/pdf' && $file->getSize() > 2 * 1024 * 1024){
            try {
                $compressedPath = $this->compress_pdf($file);
                $fileToStore = new \Illuminate\Http\File($compressedPath);
            } catch(\Exception $e) {
                return response()->json(['error' => 'PDF compression failed: ' . $e->getMessage()], 500);
            }
        } else {
            $fileToStore = $file;
        }

        try{
            Storage::disk($driver)->putFileAs($directory, $fileToStore, $filename);
        }
        catch(\Exception $e){
            return response()->json(['error'=>$e->getMessage()], 500);
        }
        finally{
            // Always clean up the temp file if it was created
            if($compressedPath && file_exists($compressedPath)){
                unlink($compressedPath);
            }
        }

        return response()->json(['success'=>'File uploaded successfully'], 200);
    }

    public function download_file($directory, $original_filename, $driver, $desiredFilename = null){
        if($desiredFilename){
            $extension = pathinfo($desiredFilename, PATHINFO_EXTENSION);
            if($extension){//if there is an extension to given filename
                $filename = $desiredFilename;
            } else {//find the extension and add it to the given filename
                $extension = pathinfo($original_filename, PATHINFO_EXTENSION);
                $filename = $desiredFilename.$extension;
            }
        } else {
            $filename = $original_filename;
        }
        try{
            ob_end_clean();
            return Storage::disk($driver)->download($directory."/".$original_filename, $filename);
        }
        catch(\Exception $e){
            return response()->json(['error'=>$e->getMessage()], 500);
        }
    }

    public function delete_file($directory, $original_filename, $driver){
        try{
            if(!Storage::disk($driver)->exists($directory."/".$original_filename)){
                return response()->json(['error'=>'File not found'], 404);
            }
            Storage::disk($driver)->delete($directory."/".$original_filename);
            return response()->json(['success'=>'File deleted successfully'], 200);
        }
        catch(\Exception $e){
            return response()->json(['error'=>$e->getMessage()], 500);
        }
    }

    public function delete_directory($directory, $driver){
        try{
            Storage::disk($driver)->deleteDirectory($directory);
        }
        catch(\Exception $e){
            return response()->json(['error'=>$e->getMessage()], 500);
        }
        return response()->json(['success'=>'Directory deleted successfully'], 200);   
    }

    public function download_directory_as_zip($directory, $exclude = []) {
        set_time_limit(0);
        ini_set('max_execution_time', 0);

        // Generate path but DON'T let tempnam create the file
        $tempZipName = 'dir_zip_' . Str::random(10) . '.zip';
        $tempZipFile = storage_path('app/tmp/' . $tempZipName);

        // Ensure the tmp directory exists
        if (!file_exists(storage_path('app/tmp'))) {
            mkdir(storage_path('app/tmp'), 0755, true);
        }

        $zip = new ZipArchive();
        if ($zip->open($tempZipFile, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            return response()->json(['error' => 'Failed to create zip archive'], 500);
        }

        $files = Storage::allFiles($directory);
        foreach ($files as $file) {
            $relativePath = str_replace($directory . '/', '', $file);
            foreach($exclude as $ex){
                if(Str::startsWith($relativePath, $ex.'/')) continue 2;
            }
            $zip->addFile(Storage::path($file), $relativePath);
        }
        $zip->close();

        // Verify zip was actually created
        if (!file_exists($tempZipFile)) {
            return response()->json(['error' => 'Zip file was not created'], 500);
        }

        ini_restore('max_execution_time');

        $zipFileName = $directory === '/' ? 'root_directory' : basename($directory);

        $headers = [
            'Content-Type'        => 'application/zip',
            'Content-Disposition' => 'attachment; filename="' . $zipFileName . '.zip"',
        ];

        while (ob_get_level()) ob_end_clean();

        try {
            return Response::download($tempZipFile, $zipFileName . '.zip', $headers)
                ->deleteFileAfterSend(true);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    } 
    private function compress_pdf($file, $targetSizeKB = 2048)
    {
        // Check if Ghostscript is available
        $gsPath = trim(shell_exec('which gs'));
        if(empty($gsPath)){
            throw new Exception('Ghostscript is not installed on this server.');
        }

        $inputPath = $file->getRealPath();
        $outputPath = sys_get_temp_dir() . '/' . uniqid('compressed_', true) . '.pdf';

        $gsSettings = 'ebook';

        $command = sprintf(
            'gs -sDEVICE=pdfwrite -dCompatibilityLevel=1.4 -dPDFSETTINGS=/%s ' .
            '-dNOPAUSE -dQUIET -dBATCH -sOutputFile=%s %s 2>&1',
            $gsSettings,
            escapeshellarg($outputPath),
            escapeshellarg($inputPath)
        );

        shell_exec($command);

        if (!file_exists($outputPath) || filesize($outputPath) === 0) {
            throw new Exception('PDF compression failed.');
        }

        return $outputPath;
    }
}

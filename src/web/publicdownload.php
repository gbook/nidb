<?
 // ------------------------------------------------------------------------------
 // NiDB publicdownload.php
 // Copyright (C) 2004 - 2026
 // Gregory A Book <gregory.book@hhchealth.org> <gbook@gbook.org>
 // Olin Neuropsychiatry Research Center, Hartford Hospital
 // ------------------------------------------------------------------------------
 // GPLv3 License:

 // This program is free software: you can redistribute it and/or modify
 // it under the terms of the GNU General Public License as published by
 // the Free Software Foundation, either version 3 of the License, or
 // (at your option) any later version.

 // This program is distributed in the hope that it will be useful,
 // but WITHOUT ANY WARRANTY; without even the implied warranty of
 // MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 // GNU General Public License for more details.

 // You should have received a copy of the GNU General Public License
 // along with this program.  If not, see <http://www.gnu.org/licenses/>.
 // ------------------------------------------------------------------------------


/* Serves one public download's file from [downloaddir]/public/<id>/ (outside the docroot). Any
   logged-in user may download from a dataset with no access grants; a dataset with grants is limited
   to users with unexpired access, plus admins. Only complete downloads are served. Supports HTTP Range
   requests so large downloads can be resumed. Design: doc/public-downloads.md */

define("LEGIT_REQUEST", true);

session_start();

require "functions.php";
require "includes_php.php"; /* redirects to login.php if not logged in */

/* answer 404 for "feature off", "no such download", "not allowed" and "not ready", so download ids can't be probed */
function NotFound() {
	http_response_code(404);
	exit('Download not found, or you do not have permission to access it');
}

if (empty($GLOBALS['cfg']['enablepublicdownloads']))
	NotFound();

$publicdownloadid = (int)GetVariable("id");
if ($publicdownloadid < 1)
	NotFound();

$sqlstring = "select dl.download_filename, dl.download_format from public_downloads dl join public_datasets d on d.publicdataset_id = dl.publicdataset_id where dl.publicdownload_id = ? and dl.download_status = 'complete' and " . PublicDatasetAccessSQL();
$params = array_merge(array($publicdownloadid), PublicDatasetAccessParams());
$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
mysqli_stmt_bind_param($stmt, 'iii', ...$params);
$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
mysqli_stmt_close($stmt);
if (!$result || (mysqli_num_rows($result) < 1))
	NotFound();
$row = mysqli_fetch_array($result, MYSQLI_ASSOC);

$path = GetPublicDownloadPath($publicdownloadid, $row['download_filename']);
if (($path == "") || !is_file($path)) {
	http_response_code(404);
	exit('The file for this download does not exist. Contact the NiDB administrator');
}

switch ($row['download_format']) {
	case "zip": $contenttype = "application/zip"; break;
	case "7zip": $contenttype = "application/x-7z-compressed"; break;
	default: $contenttype = "application/octet-stream";
}
/* count the download. A resumed download sends more Range requests for the same file, so only count a
   request that starts at the beginning of the file (no Range, or a Range from byte 0), and never a HEAD */
$range = trim($_SERVER['HTTP_RANGE'] ?? '');
if ((($_SERVER['REQUEST_METHOD'] ?? 'GET') != 'HEAD') && (($range == '') || preg_match('/^bytes=0*-/', $range))) {
	$sqlstring = "update public_downloads set num_times_downloaded = coalesce(num_times_downloaded, 0) + 1 where publicdownload_id = ?";
	$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
	mysqli_stmt_bind_param($stmt, 'i', $publicdownloadid);
	MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$publicdownloadid]);
	mysqli_stmt_close($stmt);
}

StreamFile($path, basename($path), $contenttype);
?>

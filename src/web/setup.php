<?
 // ------------------------------------------------------------------------------
 // NiDB setup.php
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
	declare(strict_types = 1);

	/* allow the page to run for 2 minutes. necessary for the schema update */
	set_time_limit(120);
	
	define("LEGIT_REQUEST", true);
	session_start();
	ob_start(); /* buffer output so POST/Redirect/GET (a header('Location') redirect) works despite the HTML rendered below */
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>NiDB - Setup</title>
	</head>
	
	<style>
		.e { font-weight: bold; color: #444; }
	</style>

<body>
	<div id="wrapper">
<?
	require "functions.php";
	require "includes_html.php";

	/* CSRF token for the setup forms (setup.php doesn't load includes_php.php, which mints it elsewhere) */
	if (empty($_SESSION['csrftoken']))
		$_SESSION['csrftoken'] = bin2hex(random_bytes(32));

	/* check if the .cfg file exists, and what type of installation this is: setup/upgrade */
	/* LoadConfig searches the same locations the rest of the site uses; quiet=true returns null if none found */
	$cfgexists = false;
	$installtype = "install";
	$cfg = LoadConfig(true);
	if ($cfg != null) {
		/* load the config, but still treat the page as a setup */
		$cfgexists = true;
		/* probably need to prompt the user if the nidbdir variable is blank */
		if (($cfg['nidbdir'] ?? '') == '') {
			if (file_exists("/nidb")) {
				$cfg['nidbdir'] = "/nidb";
				$installtype = "upgrade";
			}
		}
		elseif (file_exists($cfg['nidbdir'])) {
			$installtype = "upgrade";
		}
	}
	else {
		$cfg = array();
	}

	/* check if the client can run this page. ie, is it in the list of safe IPs */
	$cfg['setupips'] = ($cfg['setupips'] ?? '') . ",::1,127.0.0.1,localhost";
	/* if this is a first time install (no config file yet), allow the requestor's IP address. Remember it
	   in the session so the installer can still reach the completion page after the config file is written */
	if (!$cfgexists) {
		$_SESSION['setupinstallip'] = $_SERVER['REMOTE_ADDR'];
	}
	if (($_SESSION['setupinstallip'] ?? '') === $_SERVER['REMOTE_ADDR']) {
		$cfg['setupips'] .= "," . $_SERVER['REMOTE_ADDR'];
	}

	$valid = false;
	$iplist = explode(",", $cfg['setupips']);
	foreach ($iplist as $ip) {
		if (trim($ip) == $_SERVER['REMOTE_ADDR'])
			$valid = true;
	}
	/* a logged-in site admin can run setup from any IP. The IP list above still works when the database or
	   logins are broken, such as partway through an upgrade */
	if (!$valid && $cfgexists)
		$valid = IsSetupSiteAdmin($cfg);
	if (!$valid) {
		echo "<br><br>";
		Notice("<b>You are not allowed to access this page.</b> Setup/upgrade functionality is only available to localhost, specified IP addresses, and site admins who are <a href=\"login.php\">logged in</a>. Your IP is " . $_SERVER['REMOTE_ADDR']);
		exit(0);
	}
	
	
	/* ----- setup variables ----- */
	$step = GetVariable("step");

	$c['debug'] = GetVariable("debug");
	$c['hideerrors'] = GetVariable("hideerrors");
	
	$c['mysqlhost'] = GetVariable("mysqlhost");
	$c['mysqluser'] = GetVariable("mysqluser");
	$c['mysqlpassword'] = GetVariable("mysqlpassword");
	$c['mysqldatabase'] = GetVariable("mysqldatabase");
	$c['mysqlclusteruser'] = GetVariable("mysqlclusteruser");
	$c['mysqlclusterpassword'] = GetVariable("mysqlclusterpassword");

	$c['modulefileiothreads'] = GetVariable("modulefileiothreads");
	$c['moduleexportthreads'] = GetVariable("moduleexportthreads");
	$c['moduleimportthreads'] = GetVariable("moduleimportthreads");
	$c['modulemriqathreads'] = GetVariable("modulemriqathreads");
	$c['modulepipelinethreads'] = GetVariable("modulepipelinethreads");
	$c['moduleimportuploadedthreads'] = GetVariable("moduleimportuploadedthreads");
	$c['moduleqcthreads'] = GetVariable("moduleqcthreads");
	$c['moduleuploadthreads'] = GetVariable("moduleuploadthreads");
	$c['modulebackupthreads'] = GetVariable("modulebackupthreads");
	$c['moduleauditthreads'] = GetVariable("moduleauditthreads");
	$c['moduleminipipelinethreads'] = GetVariable("moduleminipipelinethreads");
	$c['modulemaintenancethreads'] = GetVariable("modulemaintenancethreads");
	$c['moduleexportnonimagingthreads'] = GetVariable("moduleexportnonimagingthreads");
	
	$c['emailusername'] = GetVariable("emailusername");
	$c['emailpassword'] = GetVariable("emailpassword");
	$c['emailserver'] = GetVariable("emailserver");
	$c['emailport'] = GetVariable("emailport");
	$c['emailfrom'] = GetVariable("emailfrom");
	
	$c['adminemail'] = GetVariable("adminemail");
	$c['emailonerror'] = GetVariable("emailonerror");
	$c['siteurl'] = GetVariable("siteurl");
	$c['version'] = GetVariable("version");
	$c['sitename'] = GetVariable("sitename");
	$c['sitecolor'] = GetVariable("sitecolor");
	$c['ispublic'] = GetVariable("ispublic");
	$c['sitetype'] = GetVariable("sitetype");
	$c['allowphi'] = GetVariable("allowphi");
	$c['redcapurl'] = GetVariable("redcapurl");
	$c['redcaptoken'] = GetVariable("redcaptoken");
	$c['uploadsizelimit'] = GetVariable("uploadsizelimit");
	$c['displayrecentstudies'] = GetVariable("displayrecentstudies");
	$c['displayrecentstudydays'] = GetVariable("displayrecentstudydays");

	$c['enableremoteconn'] = GetVariable("enableremoteconn");
	$c['enablecalendar'] = GetVariable("enablecalendar");
	$c['enablepipelines'] = GetVariable("enablepipelines");
	$c['enabledatamenu'] = GetVariable("enabledatamenu");
	$c['enablerdoc'] = GetVariable("enablerdoc");
	$c['enablepublicdownloads'] = GetVariable("enablepublicdownloads");
	$c['enablewebexport'] = GetVariable("enablewebexport");

	$c['setupips'] = GetVariable("setupips");
	$c['allowselfsignup'] = GetVariable("allowselfsignup");
	$c['allowselfsignupdomains'] = GetVariable("allowselfsignupdomains");

	$c['backupsize'] = GetVariable("backupsize");
	$c['backupdevice'] = GetVariable("backupdevice");
	$c['backupserver'] = GetVariable("backupserver");
	
	$c['enablecsa'] = GetVariable("enablecsa");
	$c['importchunksize'] = GetVariable("importchunksize");
	$c['numretry'] = GetVariable("numretry");
	$c['enablenfs'] = GetVariable("enablenfs");
	$c['enableftp'] = GetVariable("enableftp");
	$c['allowrawdicomexport'] = GetVariable("allowrawdicomexport");

	$c['fsldir'] = GetVariable("fsldir");
	
	$c['usecluster'] = GetVariable("usecluster");
	$c['queuename'] = GetVariable("queuename");
	$c['queueuser'] = GetVariable("queueuser");
	$c['clustersubmithost'] = GetVariable("clustersubmithost");
	$c['clustersubmituser'] = GetVariable("clustersubmituser");
	$c['qsubpath'] = GetVariable("qsubpath");
	$c['clusteruser'] = GetVariable("clusteruser");
	$c['clusternidbpath'] = GetVariable("clusternidbpath");
	$c['qcpath'] = GetVariable("qcpath");
	$c['clusterqcpath'] = GetVariable("clusterqcpath");

	$c['enablecas'] = GetVariable("enablecas");
	$c['casserver'] = GetVariable("casserver");
	$c['casport'] = GetVariable("casport");
	$c['cascontext'] = GetVariable("cascontext");
	
	$c['localftphostname'] = GetVariable("localftphostname");
	$c['localftpusername'] = GetVariable("localftpusername");
	$c['localftppassword'] = GetVariable("localftppassword");

	$c['nidbdir'] = GetVariable("nidbdir");
	$c['webdir'] = GetVariable("webdir");
	$c['lockdir'] = GetVariable("lockdir");
	$c['logdir'] = GetVariable("logdir");
	$c['mountdir'] = GetVariable("mountdir");
	$c['qcmoduledir'] = GetVariable("qcmoduledir");

	$c['archivedir'] = GetVariable("archivedir");
	$c['archivedir1'] = GetVariable("archivedir1");
	$c['archivedir2'] = GetVariable("archivedir2");
	$c['archivedir3'] = GetVariable("archivedir3");
	$c['archivedir4'] = GetVariable("archivedir4");
	$c['backupdir'] = GetVariable("backupdir");
	$c['backupstagingdir'] = GetVariable("backupstagingdir");
	$c['exportdir'] = GetVariable("exportdir");
	$c['importdir'] = GetVariable("importdir");
	$c['incomingdir'] = GetVariable("incomingdir");
	$c['packageimportdir'] = GetVariable("packageimportdir");
	$c['problemdir'] = GetVariable("problemdir");
	$c['downloaddir'] = GetVariable("downloaddir");
	$c['uploaddir'] = GetVariable("uploaddir");
	$c['uploadeddir'] = GetVariable("uploadeddir");
	$c['uploadstagingdir'] = GetVariable("uploadstagingdir");
	$c['tmpdir'] = GetVariable("tmpdir");
	$c['deleteddir'] = GetVariable("deleteddir");
	
	$c['analysisdir'] = GetVariable("analysisdir");
	$c['analysisdirb'] = GetVariable("analysisdirb");
	$c['clusteranalysisdir'] = GetVariable("clusteranalysisdir");
	$c['clusteranalysisdirb'] = GetVariable("clusteranalysisdirb");
	$c['groupanalysisdir'] = GetVariable("groupanalysisdir");

	$noconfig = GetVariable("noconfig");
	$systemmessage = GetVariable("systemmessage");
	$messageid = GetVariable("messageid");

	$rootpassword = GetVariable("rootpassword");
	$rowlimit = (int)(GetVariable("rowlimit") ?? 0);
	$debugonly = (bool)GetVariable("debugonly");
	$renameorphans = (bool)GetVariable("renameorphans");
	/* scrub the root password from the request so SQL error dumps (which print/log/email $_POST) can't leak it */
	unset($_POST['rootpassword'], $_GET['rootpassword'], $_REQUEST['rootpassword']);
	
	/* determine the setup step. The two mutating steps (database2 = schema install/upgrade,
	   setupcomplete = write config) use POST/Redirect/GET: run the handler, stash its output,
	   then redirect to a GET of the same step so a refresh/Back doesn't re-run it */
	$ispost = ($_SERVER['REQUEST_METHOD'] === 'POST');
	switch ($step) {
		case 'testemail':
			echo TestEmail();
			break;
		case 'welcome':
			DisplayWelcomePage();
			break;
		case 'systemcheck':
			DisplaySystemCheckPage();
			break;
		case 'database1':
			DisplayDatabase1Page();
			break;
		case 'database2':
			if ($ispost) {
				ob_start();
				/* the schema install/upgrade must come from this site's own form (CSRF token) */
				if (VerifyCSRFToken()) {
					/* anything thrown during the setup must not end the page; show it with the rest of the
					   results so the admin still gets the results page and the Next button */
					try {
						SetupDatabase($rootpassword, $rowlimit, $debugonly, $renameorphans);
					}
					catch (Throwable $e) {
						?>
						<div class="ui error message">
							<div class="header"><i class="exclamation circle icon"></i>Database setup stopped with an error</div>
							<?=htmlspecialchars($e->getMessage())?> (<?=htmlspecialchars(basename($e->getFile()))?> line <?=$e->getLine()?>)<br>
							Fix the error then run the database setup again
						</div>
						<?
					}
				}
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("setup.php?step=database2");
			}
			DisplayDatabase2Page();
			break;
		case 'config':
			DisplayConfigPage();
			break;
		case 'updateconfig':
			DisplaySetupCompletePage();
			break;
		case 'setupcomplete':
			if ($ispost) {
				ob_start();
				/* writing nidb.cfg must come from this site's own form (CSRF token) */
				if (VerifyCSRFToken())
					WriteConfig($c);
				$_SESSION['flash'] = ob_get_clean();
				RedirectTo("setup.php?step=setupcomplete");
			}
			DisplaySetupCompletePage();
			break;
		default:
			DisplayWelcomePage();
	}
	
	
	/* ------------------------------------ functions ------------------------------------ */


	/* -------------------------------------------- */
	/* ------- IsSetupSiteAdmin ------------------- */
	/* -------------------------------------------- */
	/* Is this session logged in as an active site admin? setup.php doesn't load includes_php.php (the database
	   may not work yet), so this checks the account itself, on its own connection. Any database problem means
	   false, with no output. Selects * because the users table may still have an older schema */
	function IsSetupSiteAdmin($cfg) {
		$username = (string)($_SESSION['username'] ?? '');
		if ((($_SESSION['validlogin'] ?? '') !== "true") || (($_SESSION['userid'] ?? '') == '') || (trim($username) == ''))
			return false;

		$row = null;
		mysqli_report(MYSQLI_REPORT_OFF);
		try {
			$link = @mysqli_connect((string)($cfg['mysqlhost'] ?? ''), (string)($cfg['mysqluser'] ?? ''), (string)($cfg['mysqlpassword'] ?? ''), (string)($cfg['mysqldatabase'] ?? ''));
			if (!$link)
				return false;
			$stmt = mysqli_prepare($link, "select * from users where username = ?");
			if ($stmt) {
				mysqli_stmt_bind_param($stmt, 's', $username);
				if (mysqli_stmt_execute($stmt)) {
					$result = mysqli_stmt_get_result($stmt);
					$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
				}
				mysqli_stmt_close($stmt);
			}
			mysqli_close($link);
		}
		catch (Throwable $e) {
			return false;
		}

		/* same checks as includes_php.php: enabled, not deleted, and the password hasn't changed since login */
		if (!$row || (SessionAccountError($row) != ""))
			return false;
		return ((int)($row['user_issiteadmin'] ?? 0) == 1);
	}


	/* -------------------------------------------- */
	/* ------- TestEmail -------------------------- */
	/* -------------------------------------------- */
	function TestEmail() {
		$to = $GLOBALS['cfg']['adminemail'];
		$subject = "Testing email send from " . $GLOBALS['cfg']['sitename'] . " (" . $GLOBALS['cfg']['siteurl'] . ")";
		$body = "If you receive this message, your NiDB email is working";
		
		/* send the email */
		if (!SendEmail($to,$subject,$body, 1, 0)) {
			return "System error. Unable to send email!";
		}
		return "Test email sent to " . htmlspecialchars($to ?? '');
	}
	
	
	/* -------------------------------------------- */
	/* ------- DisplayWelcomePage ----------------- */
	/* -------------------------------------------- */
	function DisplayWelcomePage() {
		
		$disabled = "";
		/* accept any .sql or .sql.gz file in backupdir that was modified today (includes the maintenance
		   module's automatic NiDB-*.sql.gz dumps), or the legacy /nidb/data/nidb-backup-YYYY-MM-DD.sql[.gz] */
		$backupdir = rtrim(trim($GLOBALS['cfg']['backupdir'] ?? ''), '/');
		if ($backupdir == "") { $backupdir = "/nidb/data/backup"; }
		$backupbase = "$backupdir/nidb-backup-" . date('Y-m-d');
		$todaystart = strtotime('today');
		$candidates = glob("$backupdir/*.{sql,sql.gz}", GLOB_BRACE) ?: array();
		$legacybase = "/nidb/data/nidb-backup-" . date('Y-m-d');
		$candidates[] = "$legacybase.sql";
		$candidates[] = "$legacybase.sql.gz";
		$backupfile = "";
		$backupfound = false;
		foreach ($candidates as $f) {
			if (is_file($f) && (filesize($f) > 0) && (filemtime($f) >= $todaystart)) {
				$backupfile = $f;
				$backupfound = true;
				break;
			}
		}
		
		$color1 = "warning";
			
		if ($backupfound) {
			$color2 = "success";
			$icon2 = "check circle";
		}
		else {
			$disabled = "disabled";
			$color2 = "error";
			$icon2 = "exclamation circle";
		}
		
		?>
		<?=DisplaySetupMenu("welcome")?>
		<br><br><br><br>
		<script>
			function CopyToClipboard(id) {
				/* Get the text field */
				var copyText = document.getElementById(id);

				/* Select the text field */
				copyText.select();
				copyText.setSelectionRange(0, 99999); /* For mobile devices */

				/* Copy the text inside the text field */
				navigator.clipboard.writeText(copyText.value);

				/* Alert the copied text */
				alert("Text copied!");
			}
		</script>
		<div class="ui container">
			<div class="ui segment" style="border: 2px solid #222">
				<h1>Welcome to the NiDB setup</h1>
				The following pages will guide you through the NiDB setup/upgrade process
				
				<br><br><br>
				
				<? if ($GLOBALS['installtype'] == "install") {
					$disabled = "";
				?>
				<div class="ui message">
					<h3>This is a new installation</h3>
				</div>
				
				<?
				} else {
				?>
				
				<div class="ui message">
					<h3>Perform the following before continuing with the setup</h3>
					
					<div class="ui <?=$color1?> message">
						<i class="large exclamation circle icon"></i> <b>Disable access to NiDB during the upgrade</b>
						<p style="color: black">This can be done by setting the config file <code><?=$GLOBALS['cfg']['cfgpath'] ?? ''?></code> variable <code>[offline] = 1</code>. Change it back to 0 to enable NiDB.</p>
					</div>
						
					<div class="ui <?=$color2?> message" style="text-align: left">
						<i class="large <?=$icon2?> icon"></i> <b>Backup your database</b>
						<p style="color: black"> <? if ($backupfound) { ?>Found today's backup <code><?=htmlspecialchars($backupfile)?></code>.<? } ?> Upgrade cannot continue until a <code>.sql</code> or <code>.sql.gz</code> backup dated today exists in <code><?=htmlspecialchars($backupdir)?></code> (yes, even during the initial install. This will make sure you are familiar with the database backup process). Use the following command to backup your database. Replace PASSWORD with the <tt>nidb</tt> account password. This will be <tt>password</tt> for the initial install.</p>
						<div class="ui fluid action input">
							<input type="text" value="mysqldump --max_allowed_packet=1G --single-transaction --compact -u<?=htmlspecialchars($GLOBALS['cfg']['mysqluser'] ?? 'nidb')?> -pPASSWORD <?=htmlspecialchars($GLOBALS['cfg']['mysqldatabase'] ?? 'nidb')?> | gzip &gt; <?=htmlspecialchars($backupbase)?>.sql.gz" style="font-family: monospace" id="backuptxt">
							<button class="ui button" onClick="CopyToClipboard('backuptxt')" title="Copy only works when HTTPS is enabled :("><i class="copy icon"></i> Copy</button>
						</div>
						<p style="color: black">Run the above command, then come back to this page and refresh.</p>
					</div>
				</div>
				<? } ?>
			</div>
		</div>
		
		<div class="ui bottom fixed inverted huge menu">
			<div class="ui inverted huge right menu">
				<div class="item">
					<? if ($disabled == "disabled") { ?>
					<div class="ui huge right pointing orange label">
						Cannot continue upgrade until database is backed up
					</div>
					<? } else { ?>
					<div class="ui huge right pointing green label">
						Click Next to continue
					</div>
					<? } ?>
					<a class="ui inverted <?=$disabled?> huge button" href="setup.php?step=systemcheck">Next <i class="arrow alternate circle right icon"></i></a>
				</div>
			</div>
		</div>
		<?
		
	}


	/* -------------------------------------------- */
	/* ------- DisplaySystemCheckPage ------------- */
	/* -------------------------------------------- */
	function DisplaySystemCheckPage() {
		
		?>
		<?=DisplaySetupMenu("systemcheck")?>
		<br><br><br><br><br>
		<div class="ui container">
			<div class="ui segment" style="border: 2px solid #222">

				<h2>Linux pre-requistites</h2><br>
				<?
				$freeOutput = shell_exec("free -g");
				$memory = ($freeOutput !== null && $freeOutput !== false) ? (preg_split('/\s+/', $freeOutput)[8] ?? "?") : "?";

				$cores = (int)shell_exec("cat /proc/cpuinfo | grep processor | wc -l");

				/* check the MariaDB version */
				$mariadb = shell_exec("mysql --version");
				if ($mariadb === null || $mariadb === false)
					$mariadbver = "<span style='color:red'>Not Installed</span>";
				else
					$mariadbver = str_replace("-MariaDB,", "", preg_split('/\s+/', $mariadb)[4] ?? "");

				$mvers = explode(".", $mariadbver);
				if ($mvers[0] < 10) {
					$mariadbver = "<span style='color:red'>$mariadbver (must be version 10.0+)</span>";
				}

				/* check the httpd version */
				$httpd = $_SERVER['SERVER_SOFTWARE'] ?? null;
				if ($httpd === null || $httpd === false)
					$httpdver = "<span style='color:red'>Not Installed</span> ... how are you viewing this?";
				else
					$httpdver = str_replace("Apache/", "", preg_split('/\s+/', $httpd)[0] ?? "");

				/* check the image magick version */
				$imagemagick = shell_exec("convert -version");
				if ($imagemagick === null || $imagemagick === false)
					$imagemagickver = "<span style='color:red'>Not Installed</span>";
				else
					$imagemagickver = preg_split('/\s+/', $imagemagick)[2] ?? "";

				/* check the PHP version */
				$phpversion = phpversion();
				$mvers = explode(".", $phpversion);
				if ($mvers[0] < 7) {
					$phpver = "<span style='color:red'>$phpversion (must be version 7.0+)</span>";
				}
				else
					$phpver = $phpversion;

				?>
				<table cellpadding="5">
					<tr>
						<td align="right">OS</td>
						<td><?=php_uname();?></td>
					</tr>
					<tr>
						<td align="right">CPU Cores</td>
						<td><?=$cores;?></td>
					</tr>
					<tr>
						<td align="right">System memory</td>
						<td><?=$memory;?> GB</td>
					</tr>
					<tr>
						<td align="right">Apache&nbsp;(httpd)</td>
						<td><b><?=$httpdver?></b> &nbsp; <span class="tiny"><?=$httpd?></span></td>
					</tr>
					<tr>
						<td align="right">MariaDB&nbsp;(mysql)</td>
						<td><b><?=$mariadbver?></b> &nbsp; <span class="tiny"><?=$mariadb?></span></td>
					</tr>
					<tr>
						<td align="right">PHP</td>
						<td><b><?=$phpver?></b></td>
					</tr>
					<tr>
						<td align="right">ImageMagick</td>
						<td><b><?=$imagemagickver?></b> &nbsp; <span class="tiny"><?=$imagemagick?></span></td>
					</tr>
				</table>
				<br><br>
				If any packages are missing or the incorrect version, install them using yum or other methods. Then come back and refresh this page.
				<br><br>
				<h2>NiDB</h2><br>
				<?
				
				if ($GLOBALS['cfgexists']) {
					if (($GLOBALS['cfg']['nidbdir'] ?? '') == '') {
						?>
						The NiDB root directory was not defined in the config file. Go to <a href="settings.php">NiDB Settings</a> to update the <code>nidbrootdir</code> variable to reflect the installation directory of NiDB. This should be something similar to <code>/nidb</code>. The new <code>nidb.sql</code> schema file should then be located in that directory.
						<?
					}
					else {
						if (file_exists($GLOBALS['cfg']['nidbdir'])) {
							?>
							An existing NiDB installation was found at <code><?=$GLOBALS['cfg']['nidbdir']?></code> and valid config file was found at <code><?=$GLOBALS['cfg']['cfgpath']?></code>
							<br><br>
							<div class="ui orange message"><h3 class="ui header">The existing installation will be upgraded</h3></div>
							<?
						}
					}
				}
				elseif (file_exists("/nidb")) {
					?>
					Config file not found but an NiDB installation directory was found at <code>/nidb</code>. You are most likely in the middle of the first-time setup process.
					<br>
					<div class="ui orange message"><h3 class="ui header">A new installation will be configured</h3></div>
					<?
				}
				else {
					?>
					No config file or NiDB installation directory found.
					<br><br>
					<b>First-time Setup</b> via the website can only be run after the NiDB .rpm has been installed. Please install the .rpm first then come back to this page.
					<br>
					<b>Upgrade</b> can only be run on an existing installation.
					<?
				}
				
				?>
			</div>
		</div>

		<div class="ui bottom fixed inverted huge menu">
			<div class="ui inverted huge right menu">
				<div class="item">
					<a class="ui inverted large button" href="setup.php"><i class="arrow alternate circle left icon"></i>&nbsp;Back</a>
				</div>
				<div class="item">
					<a class="ui inverted huge button" href="setup.php?step=database1">Next <i class="arrow alternate circle right icon"></i></a>
				</div>
			</div>
		</div>
		<?
		
	}


	/* -------------------------------------------- */
	/* ------- DisplayDatabase1Page --------------- */
	/* -------------------------------------------- */
	function DisplayDatabase1Page() {
		?>
		<?=DisplaySetupMenu("database1")?>
		<br><br><br><br><br>
		<div class="ui container">
			<div class="ui segment" style="border: 2px solid #222">
				<h2>Database connection parameters</h2>
				<br>
				<br>
				<form method="post" action="setup.php" name="theform">
				<input type="hidden" name="step" value="database2">
				<?=CSRFTokenField()?>
				<table class="t">
					<tr>
						<td>MariaDB server</td>
						<td>
							<? if (($GLOBALS['cfg']['mysqlhost'] ?? '') == "") { ?>
							localhost
							<? } else { ?>
							<span style="color: darkred; font-weight: bold"><?=$GLOBALS['cfg']['mysqlhost']?></span><br>
							<span class="tiny">Loaded from config file</span>
							<? }?>
						</td>
					</tr>
					<tr>
						<td>Database name</td>
						<td>
							<? if (($GLOBALS['cfg']['mysqldatabase'] ?? '') == "") { ?>
							nidb
							<? } else { ?>
							<span style="color: darkred; font-weight: bold"><?=$GLOBALS['cfg']['mysqldatabase']?></span><br>
							<span class="tiny">Loaded from config file</span>
							<? }?>
						</td>
					</tr>
					<tr>
						<td>MariaDB root password<br><span class="tiny" style="font-weight: normal">root access to DB required to setup tables</span></td>
						<td>
							<? if ( (($GLOBALS['cfg']['mysqlpassword'] ?? '') == "") || (($GLOBALS['cfg']['mysqluser'] ?? '') != 'root') ) { ?>
							<input class="ui input" type="password" required name="rootpassword"><br><span class="tiny">Password is <tt>password</tt> if this is the <u>first</u> NiDB installation.<br>Otherwise enter the current MariaDB root password</span>
							<? } else {
								$len = strlen($GLOBALS['cfg']['mysqlpassword']);
								$pwstars = str_repeat("*",$len);
								?>
							<span style="color: darkred; font-weight: bold"><?=$pwstars?></span><br>
							<span class="tiny">Loaded from config file</span>
							<? } ?>
						</td>
					</tr>
					<tr>
						<td>MariaDB username<br><span class="tiny" style="font-weight: normal">NiDB will run as this user</span></td>
						<td>
							<? if (($GLOBALS['cfg']['mysqluser'] ?? '') == "") { ?>
							nidb
							<? } else { ?>
							<span style="color: darkred; font-weight: bold"><?=$GLOBALS['cfg']['mysqluser']?></span><br>
							<span class="tiny">Loaded from config file</span>
							<? }?>
						</td>
					</tr>
					<tr>
						<td colspan="2"><br>Upgrade Options</td>
					</tr>
					<tr>
						<td>Row Limit<br><span class="tiny" style="font-weight: normal">Do not update tables with more than N rows.<br>Leave at 0 to update all tables</span></td>
						<td><input class="ui input" type="number" value="0" name="rowlimit"></td>
					</tr>
					<tr>
						<td>Debug Only<br><span class="tiny" style="font-weight: normal">This will not update the database</span></td>
						<td><input class="ui input" type="checkbox" value="1" name="debugonly"></td>
					</tr>
					<tr>
						<td>Rename tables not in schema<br><span class="tiny" style="font-weight: normal">Tables in the database but not in <code>nidb.sql</code> are renamed to <code>deprecated_*</code>.<br>Unchecked, they are only listed</span></td>
						<td><input class="ui input" type="checkbox" value="1" name="renameorphans"></td>
					</tr>
				</table>
				</form>
				<br><br>
				<?
				$schemafile = FindSchemaFile();
				
				if ($schemafile == "") {
					?>
					<br><br>
					<div class="ui warning message">
					<code>nidb.sql</code> not found in <code>/nidb</code> or <code>/nidb/setup</code>... <b><?=$GLOBALS['installtype']?> cannot proceed</b>
					</div>
					<br><br>
					<?
					return;
				}
				else {
					?>
					<div class="ui message">
					Found SQL schema <code><?=$schemafile?></code> with file date of <?=date('Y-m-d H:i:s', filemtime($schemafile))?>
					</div>
					<?
				}
				?>
			</div>
		</div>
		
		<div class="ui bottom fixed inverted huge menu">
			<div class="ui inverted huge right menu">
				<div class="item">
					<a class="ui inverted large button" href="setup.php?step=systemcheck"><i class="arrow alternate circle left icon"></i>&nbsp;Back</a>
				</div>
				<div class="item">
					<button class="ui inverted huge button" onClick="document.theform.submit()" title="This will make changes to the database. Have you backed up the original database?">Configure database <i class="arrow alternate circle right icon"></i></button>
				</div>
			</div>
		</div>
		<?
		
	}


	/* -------------------------------------------- */
	/* ------- DisplayDatabase2Page --------------- */
	/* -------------------------------------------- */
	function DisplayDatabase2Page() {
		$hasresults = isset($_SESSION['flash']) && ($_SESSION['flash'] !== '');
		?>
		<?=DisplaySetupMenu("database2")?>
		<br><br><br><br><br>
		<div class="ui container">
			<div class="ui segment" style="border: 2px solid #222; overflow: auto;">
				<h2>Database setup</h2>
				<?
				if ($hasresults) {
					ShowFlashMessage();
				}
				else {
					?>
					<div class="ui message">No database setup results to display. Go <a href="setup.php?step=database1">Back</a> to run the database setup again.</div>
					<?
				}
				?>
			</div>
		</div>
		<br><br><br><br><br>

		<div class="ui bottom fixed inverted huge menu">
			<div class="ui inverted huge right menu">
				<div class="item">
					<a class="ui inverted large button" href="setup.php?step=database1"><i class="arrow alternate circle left icon"></i>&nbsp;Back</a>
				</div>
				<div class="item">
					<a class="ui inverted huge button" href="setup.php?step=config">Next <i class="arrow alternate circle right icon"></i></a>
				</div>
			</div>
		</div>
		<?
		
	}


	/* -------------------------------------------- */
	/* ------- FindSchemaFile --------------------- */
	/* -------------------------------------------- */
	/* returns the path to nidb.sql, or "" if not found */
	function FindSchemaFile() {
		if (file_exists("/nidb/setup/nidb.sql"))
			return "/nidb/setup/nidb.sql";
		elseif (file_exists("/nidb/nidb.sql"))
			return "/nidb/nidb.sql";
		return "";
	}


	/* -------------------------------------------- */
	/* ------- RunMySQLFile ----------------------- */
	/* -------------------------------------------- */
	/* load a .sql file with the mysql CLI (needed for files with DELIMITER blocks, and for the
	 * full schema load). All arguments are shell-escaped, and the password is passed through the
	 * environment instead of the command line so it isn't visible in the process list. Any
	 * output (errors) from mysql is displayed. */
	function RunMySQLFile($rootpassword, $database, $sqlfile) {
		$systemstring = "MYSQL_PWD=" . escapeshellarg((string)$rootpassword) . " mysql -uroot " . escapeshellarg($database) . " < " . escapeshellarg($sqlfile) . " 2>&1";
		$output = trim((string)shell_exec($systemstring));
		if ($output != "") {
			?><div class="ui error message">Loading <code><?=htmlspecialchars($sqlfile)?></code> produced the following output<pre><?=htmlspecialchars($output)?></pre></div><?
			return false;
		}
		return true;
	}


	/* -------------------------------------------- */
	/* ------- SetupDatabase ---------------------- */
	/* -------------------------------------------- */
	/* creates or upgrades the database schema. All output is captured into the flash message by the caller (PRG) */
	function SetupDatabase($rootpassword, $rowlimit, $debugonly, $renameorphans) {

		if ( (($GLOBALS['cfg']['mysqlpassword'] ?? '') != "") && (($GLOBALS['cfg']['mysqluser'] ?? '') == "root") )
			$rootpassword = $GLOBALS['cfg']['mysqlpassword'];
		
		$schemafile = FindSchemaFile();
		$sqldatafile = "/nidb/setup/nidb-data.sql";
		
		if (($GLOBALS['cfg']['mysqldatabase'] ?? '') == "") {
			$database = "nidb";
		}
		else {
			$database = $GLOBALS['cfg']['mysqldatabase'];
		}
		
		$ignoredtables = array();
		?>
		<h3>Performing database setup... <? if ($debugonly) { echo "DEBUG only. No database changes"; } ?></h3>

		<?
		
		/* the database name is used as an identifier (create database, mysql CLI), so it can't be bound. Validate it instead */
		if (!preg_match('/^[A-Za-z0-9_]+$/', $database)) {
			?>
			<div class="ui error message">
				<h3>Invalid database name</h3>
				<p>The database name <code><?=htmlspecialchars($database)?></code> may only contain letters, numbers, and underscores</p>
			</div>
			<?
			return;
		}
		
		if (is_null($rootpassword)) {
			?>
			<div class="ui error message">
				<h3>Unable to connect to database</h3>
				<p>
				root MySQL password was blank
				</p>
			</div>
			<?
			return;
		}
		
		/* PHP 8.1+ mysqli throws mysqli_sql_exception on any failed query by default. The upgrade expects a
		   failed query to return false, so MySQLiQuery() can show the error and the upgrade carries on.
		   Turn exception mode off; otherwise the first SQL error ends the page before the results and the
		   Next button are shown. A failed connect is still caught below in case this is ever re-enabled */
		mysqli_report(MYSQLI_REPORT_OFF);
		try {
			$GLOBALS['linki'] = mysqli_connect('localhost', 'root', (string)$rootpassword);
		} catch (Throwable $e) { $GLOBALS['linki'] = false; }
		
		if (!$GLOBALS['linki']) {
			?>
			<div class="ui error message"><h3>Unable to connect to database</h3>
				<p>
				Error number: <?=mysqli_connect_errno()?><br>
				Error message: <?=htmlspecialchars((string)mysqli_connect_error())?>
				</p>
			</div>
			<?
			return;
		}
		
		?>
		<div class="ui success message"><i class="check circle icon"></i> Successfully connected to the database server</div>
		<?
		
		if ($schemafile == "") {
			?><div class="ui error message"><code>nidb.sql</code> not found in <code>/nidb</code> or <code>/nidb/setup</code>. This file should have been provided by the installer</div><?
			return;
		}
		
		/* check if the database itself exists */
		$stmt = mysqli_prepare($GLOBALS['linki'], "select schema_name from information_schema.schemata where schema_name = ?");
		mysqli_stmt_bind_param($stmt, 's', $database);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
		$dbexists = ($result && (mysqli_num_rows($result) > 0));
		mysqli_stmt_close($stmt);
		
		if ($dbexists) {
			?><div class="ui success message"><i class="check circle icon"></i> Database '<?=$database?>' exists</div><?
			
			/* check if there are any tables */
			$stmt = mysqli_prepare($GLOBALS['linki'], "select count(*) 'count' from information_schema.tables where table_schema = ?");
			mysqli_stmt_bind_param($stmt, 's', $database);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
			$row = $result ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
			$numtables = (int)($row['count'] ?? 0);
			mysqli_stmt_close($stmt);
			
			if ($numtables > 0) {
				?>
				<div class="ui success message"><i class="check circle icon"></i> <?=$numtables?> existing tables found in '<?=$database?>' database. Upgrading SQL schema</div>
				<?
				list($ignoredtables, $errors) = UpgradeDatabase($GLOBALS['linki'], $database, $schemafile, $rowlimit, $debugonly, $renameorphans);
				
				if (count($errors) > 0) {
					?>
					<script>
						$(document).ready(function() {
							$('body').toast({
								displayTime: 0,
								class: 'error',
								position: 'bottom right',
								message: "Upgrade encountered errors. Scroll to bottom of this page to see errors. (Click this message to close it)"
							});
						});
					</script>
					
					<div class="ui error message" style="text-align: left !important;">
						<div class="header"><i class="exclamation circle icon"></i>Upgrade Errors</div>
						Fix these errors then run the database setup again
						
						<ul>
							<?
								foreach ($errors as $err) {
									echo "<li>" . htmlspecialchars((string)$err, ENT_QUOTES | ENT_SUBSTITUTE) . "\n";
								}
							?>
						</ul>
					</div>
					<?
				}

				if (!$debugonly) {
					if (file_exists($sqldatafile)) {
						RunMySQLFile($rootpassword, $database, $sqldatafile);
					}
					else {
						?><div class="ui error message"><code><?=$sqldatafile?></code> not found. This file should have been provided by the installer</div><?
					}

					RunTimeseriesPartitionMaintenance($rootpassword, $database);
				}
			}
			else {
				?><div class="ui message">No tables found in '<?=$database?>' database. Running full SQL script</div><?
				LoadFullSchema($rootpassword, $database, $schemafile, $sqldatafile, $debugonly);
			}
		}
		else {
			if ($debugonly) {
				?><div class="ui message">DEBUG only. Database '<?=$database?>' does not exist and would be created</div><?
			}
			else {
				$sqlstring = "create database `$database`";
				$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
				if (is_array($result)) {
					?><div class="ui error message">Unable to create database '<?=$database?>'</div><?
					return;
				}
				?><div class="ui success message">Created database '<?=$database?>'</div><?
			}
			
			LoadFullSchema($rootpassword, $database, $schemafile, $sqldatafile, $debugonly);
		}
		
		if (count($ignoredtables) > 0) {
			?>
			<br>
			<b>Ignored tables</b><br>
			The following tables were not updated because they have too many rows. They must be upgraded manually, for example in HeidiSQL or the <tt>mysql</tt> command line client.<br>
			<?
			echo implode2("<br>", $ignoredtables);
		}
	}


	/* -------------------------------------------- */
	/* ------- LoadFullSchema --------------------- */
	/* -------------------------------------------- */
	/* load the full schema + data files into an empty database */
	function LoadFullSchema($rootpassword, $database, $schemafile, $sqldatafile, $debugonly) {
		if ($debugonly) {
			?><div class="ui message">DEBUG only. Would load <code><?=$schemafile?></code> and <code><?=$sqldatafile?></code></div><?
			return;
		}
		
		RunMySQLFile($rootpassword, $database, $schemafile);

		if (file_exists($sqldatafile)) {
			RunMySQLFile($rootpassword, $database, $sqldatafile);
		}
		else {
			?><div class="ui error message"><code><?=$sqldatafile?></code> not found. This file should have been provided by the installer</div><?
		}

		RunTimeseriesPartitionMaintenance($rootpassword, $database);
	}


	/* -------------------------------------------- */
	/* ------- DisplayConfigPage ------------------ */
	/* -------------------------------------------- */
	function DisplayConfigPage() {
		
		?>
		<?=DisplaySetupMenu("config")?>
		<br><br><br><br><br>
		<div class="ui container">
			<? DisplaySettings("setup"); ?>
		</div>

		<br><br><br><br><br>

		<div class="ui bottom fixed inverted huge menu">
			<div class="ui inverted huge right menu">
				<div class="item">
					<a class="ui inverted large button" href="setup.php?step=database1"><i class="arrow alternate circle left icon"></i>&nbsp;Back</a>
				</div>
				<div class="item">
					<button class="ui inverted large button" onclick="document.configform.submit();">Write Config <i class="arrow alternate circle right icon"></i></button>
				</div>
			</div>
		</div>
		<?
		
	}


	/* -------------------------------------------- */
	/* ------- DisplaySetupCompletePage ----------- */
	/* -------------------------------------------- */
	function DisplaySetupCompletePage() {
		
		?>
		<?=DisplaySetupMenu("setupcomplete")?>

		<br><br><br><br><br>

		<div class="ui container">
			<? ShowFlashMessage(); ?>
			<div class="ui segment" style="border: 2px solid #222; overflow: auto;">
				<h2>Setup Complete</h2>
				Visit the <b>Admin</b> menu option to administer this instance of NiDB
			</div>
		</div>
		<br><br><br><br><br>

		<div class="ui bottom fixed inverted huge menu">
			<div class="ui inverted huge right menu">
				<div class="item">
					<a class="ui inverted large button" href="setup.php?step=config"><i class="arrow alternate circle left icon"></i>&nbsp;Back</a>
				</div>
				<div class="item">
					<a class="ui blue inverted large button" href="index.php">Done</a>
				</div>
			</div>
		</div>
		<?
		
		/* remove /nidb/setup/dbupgrade file */
		if (file_exists("/nidb/setup/dbupgrade"))
			unlink("/nidb/setup/dbupgrade");
		
	}


	/* -------------------------------------------- */
	/* ------- DisplaySetupMenu ------------------- */
	/* -------------------------------------------- */
	function DisplaySetupMenu($step) {
		?>
		<div class="ui huge inverted top fixed menu">
			<? if ($step == "welcome") { ?>
				<div class="active item">Welcome to NiDB Setup</div>
			<? } else if (in_array($step, array("systemcheck","database1","database2","config","setupcomplete"))) { ?>
				<div class="item"><i class="inverted check circle icon"></i> Welcome to NiDB Setup</div>
			<? } else { ?>
				<div class="item">Welcome to NiDB Setup</div>
			<? } ?>
			
			<? if ($step == "systemcheck") { ?>
				<div class="active item">System Check</div>
			<? } else if (in_array($step, array("database1","database2","config","setupcomplete"))) { ?>
				<div class="item"><i class="inverted check circle icon"></i> System Check</div>
			<? } else { ?>
				<div class="item">System Check</div>
			<? } ?>
			
			<? if (in_array($step, array("database1","database2"))) { ?>
				<div class="active item">Database</div>
			<? } else if (in_array($step, array("config","setupcomplete"))) { ?>
				<div class="item"><i class="inverted check circle icon"></i> Database</div>
			<? } else { ?>
				<div class="item">Database</div>
			<? } ?>

			<? if ($step == "config") { ?>
				<div class="active item">Settings</div>
			<? } else if (in_array($step, array("setupcomplete"))) { ?>
				<div class="item"><i class="inverted check circle icon"></i> Settings</div>
			<? } else { ?>
				<div class="item">Settings</div>
			<? } ?>

			<? if ($step == "setupcomplete") { ?>
				<div class="active item"><i class="inverted check circle icon"></i> Setup Complete</div>
			<? } else { ?>
				<div class="item">Setup Complete</div>
			<? } ?>
		</div>		
		<?
	}


	/* -------------------------------------------- */
	/* ------- RunTimeseriesPartitionMaintenance -- */
	/* -------------------------------------------- */
	/* Creates/refreshes the sp_timeseries_add_partition procedure and its yearly
	 * partition-maintenance event. Uses the mysql CLI (like the nidb-data.sql loads
	 * below) rather than MySQLiQuery/UpgradeDatabase's line-based parser, because this
	 * file contains a stored procedure/event body with internal semicolons that
	 * requires DELIMITER handling. Safe to run every time setup runs -- the script
	 * drops and recreates the procedure/event, and the procedure itself only creates
	 * a partition if one doesn't already exist for next year. */
	function RunTimeseriesPartitionMaintenance($rootpassword, $database) {
		$maintenancefile = "/nidb/setup/timeseries_partition_maintenance.sql";
		if (file_exists($maintenancefile)) {
			if (RunMySQLFile($rootpassword, $database, $maintenancefile)) {
				?><div class="ui success message"><i class="check circle icon"></i> Timeseries partition maintenance event installed</div><?
			}
		}
		else {
			?><div class="ui error message"><code><?=$maintenancefile?></code> not found. This file should have been provided by the installer</div><?
		}
	}


	/* -------------------------------------------- */
	/* ------- SQLQuery --------------------------- */
	/* -------------------------------------------- */
	function SQLQuery($sqlstring, $debug, $file, $line) {
		$ret = "";
		
		if ($debug)
			echo "<code>$sqlstring</code><br>";
		else {
			$result = MySQLiQuery($sqlstring, $file, $line, true);
			if (is_array($result) && ($result['error'] == 1)) {
				$ret = $result['errormsg'] . " (" . $result['sql'] . ")";
			}
		}
		
		return $ret;
	}
	

	/* -------------------------------------------- */
	/* ------- ParseSchemaTableName --------------- */
	/* -------------------------------------------- */
	/* returns the table name from a CREATE TABLE line, or "" if it can't be parsed */
	function ParseSchemaTableName($line) {
		if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([^`\s(]+)`?/i', $line, $m))
			return $m[1];
		return "";
	}


	/* -------------------------------------------- */
	/* ------- ValidateSchemaFile ----------------- */
	/* -------------------------------------------- */
	/* Pre-flight check of the schema file, run before UpgradeDatabase changes anything. A wrong,
	 * truncated, or differently-formatted file would otherwise produce bad ALTERs and cause every
	 * real table to be treated as "not in schema". Returns a list of problems (empty = OK). */
	function ValidateSchemaFile($sqlfile) {
		$problems = array();
		$contents = file_get_contents($sqlfile);
		if (($contents === false) || (trim($contents) == "")) {
			return array("Schema file [$sqlfile] is empty or unreadable");
		}
		
		/* the file must be complete (mysqldump/phpMyAdmin exports end with COMMIT;) */
		if (!preg_match('/^\s*COMMIT;\s*$/m', $contents)) {
			$problems[] = "Schema file [$sqlfile] does not contain a COMMIT; line. The file may be truncated";
		}
		
		/* count CREATE TABLE statements independently of the upgrade parser, which only recognizes
		   lines beginning with an upper-case "CREATE TABLE" */
		$numcreate = preg_match_all('/^\s*CREATE\s+TABLE\b/im', $contents);
		$tables = array();
		foreach (preg_split('/\R/', $contents) as $line) {
			$line = trim($line);
			if (substr($line,0,12) == "CREATE TABLE") {
				$tables[] = ParseSchemaTableName($line);
			}
		}
		if (count($tables) != $numcreate) {
			$problems[] = "Found $numcreate CREATE TABLE statements, but only " . count($tables) . " could be parsed";
		}
		if ($numcreate == 0) {
			$problems[] = "No CREATE TABLE statements found in [$sqlfile]";
		}
		
		/* every table name must be a plain identifier */
		foreach ($tables as $t) {
			if (!preg_match('/^[a-z0-9_]+$/', $t)) {
				$problems[] = "Unexpected table name [" . htmlspecialchars($t) . "] parsed from schema file";
			}
		}
		
		/* core tables must be present */
		foreach (array("users", "subjects", "enrollment", "studies", "projects") as $t) {
			if (!in_array($t, $tables, true)) {
				$problems[] = "Core table [$t] not found in schema file";
			}
		}
		
		return $problems;
	}


	/* -------------------------------------------- */
	/* ------- ReplaceRedesignedTables ------------ */
	/* -------------------------------------------- */
	/* Some table names were reused for a completely different design. UpgradeDatabase() only adds and
	 * changes columns, so it would keep the old columns and rows. Each table listed here is checked for
	 * a column that only the OLD design has. If the column is there, the table is renamed to
	 * deprecated_<table> (kept, not dropped) and UpgradeDatabase() then creates the new table from the
	 * schema file. Once replaced, the marker column is gone, so running the upgrade again does nothing.
	 *
	 * The marker column must not exist in the new design of the table.
	 *
	 * Returns array($replaced, $errors). $replaced lists the tables that were renamed (or, in debug
	 * mode, would be). If any $errors are returned, no tables were renamed. */
	function ReplaceRedesignedTables($linki, $database, $debug) {
		/* table => column that only the old design has */
		$replacedtables = array(
			'public_datasets'  => 'publicdataset_createdby',
			'public_downloads' => 'pd_id',
		);

		$replaced = array();
		$errors = array();
		$renames = array();

		/* check every table before renaming any, so a problem with one leaves the database unchanged */
		foreach ($replacedtables as $table => $markercol) {
			$sqlstring = "select column_name from information_schema.columns where table_schema = ? and table_name = ? and column_name = ?";
			$stmt = mysqli_prepare($linki, $sqlstring);
			mysqli_stmt_bind_param($stmt, 'sss', $database, $table, $markercol);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
			$isold = ($result && (mysqli_num_rows($result) > 0));
			mysqli_stmt_close($stmt);
			if (!$isold) {
				continue; /* missing, or already the new design */
			}

			$newname = "deprecated_$table";
			$sqlstring = "select table_name from information_schema.tables where table_schema = ? and table_name = ?";
			$stmt = mysqli_prepare($linki, $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ss', $database, $newname);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
			$targetexists = ($result && (mysqli_num_rows($result) > 0));
			mysqli_stmt_close($stmt);
			if ($targetexists) {
				$errors[] = "Table [$table] has the old design and must be replaced, but [$newname] already exists. Rename or drop [$newname], then run the database setup again";
				continue;
			}

			$renames[$table] = $newname;
		}

		if (count($errors) > 0) {
			foreach ($errors as $e) {
				echo "<span class='ui red text'>$e</span><br>";
			}
			return array(array(), $errors);
		}

		if (count($renames) == 0) {
			return array(array(), array());
		}

		$undo = array();
		foreach ($renames as $table => $newname) {
			/* identifiers come from the list above, not from user input */
			echo "Table <tt class='e'>$table</tt> has an old design that was replaced. " . ($debug ? "Would rename" : "Renaming") . " it to <tt>$newname</tt>; the new table will be created from the schema<br>";
			$e = SQLQuery("RENAME TABLE `$table` TO `$newname`", $debug, __FILE__, __LINE__);
			if ($e != "") {
				$errors[] = $e;
				echo "<span class='ui red text'>Error renaming <tt>$table</tt>: " . htmlspecialchars($e) . "</span><br>";
				break; /* stop, so the upgrade doesn't alter a table that should have been replaced */
			}
			$replaced[] = $table;
			$undo[] = "RENAME TABLE `$newname` TO `$table`;";
		}

		if (!$debug && (count($undo) > 0)) {
			echo "To undo the renames (after dropping the new tables): <code>" . implode(" ", $undo) . "</code><br>";
		}

		/* outside debug mode, the renamed tables are really gone, so the upgrade doesn't need the list */
		return array($debug ? $replaced : array(), $errors);
	}


	/* -------------------------------------------- */
	/* ------- PrepareSchemaChanges --------------- */
	/* -------------------------------------------- */
	/* Changes that UpgradeDatabase() can't make correctly by comparing columns and index names. Each
	 * one checks whether it's still needed, so running the upgrade again does nothing.
	 *
	 * Returns a list of errors. If there are any, the schema must not be applied. */
	function PrepareSchemaChanges($linki, $database, $debug) {

		/* data_dictionary.datadict_type: convert the old type names before the column is changed, otherwise
		   they become blank. The enum is widened here, and the schema then narrows it to the new names */
		$sqlstring = "select column_type from information_schema.columns where table_schema = ? and table_name = 'data_dictionary' and column_name = 'datadict_type'";
		$stmt = mysqli_prepare($linki, $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $database);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$database]);
		$row = $result ? mysqli_fetch_row($result) : null;
		mysqli_stmt_close($stmt);
		if (preg_match("/'(drug|vital|measure)'/", (string)($row[0] ?? ''))) {
			echo "Converting old variable types in <tt class='e'>data_dictionary</tt><br>";
			$sqls = array(
				"alter table `data_dictionary` modify `datadict_type` enum('drug','vital','measure','other','intervention','observation') not null",
				"update `data_dictionary` set `datadict_type` = 'intervention' where `datadict_type` = 'drug'",
				"update `data_dictionary` set `datadict_type` = 'observation' where `datadict_type` in ('vital','measure')",
			);
			foreach ($sqls as $sql) {
				$e = SQLQuery($sql, $debug, __FILE__, __LINE__);
				if ($e != "")
					return array($e);
			}
		}

		/* mr_scanparams.protocol_name: this unique key now includes project_id. An existing key with the same
		   name is never changed, so drop the old one and let the schema create it again */
		$sqlstring = "select count(*), sum(column_name = 'project_id') from information_schema.statistics where table_schema = ? and table_name = 'mr_scanparams' and index_name = 'protocol_name'";
		$stmt = mysqli_prepare($linki, $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $database);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$database]);
		$row = $result ? mysqli_fetch_row($result) : null;
		mysqli_stmt_close($stmt);
		if (((int)($row[0] ?? 0) > 0) && ((int)($row[1] ?? 0) == 0)) {
			echo "Replacing the unique key on <tt class='e'>mr_scanparams</tt><br>";
			$e = SQLQuery("alter table `mr_scanparams` drop index `protocol_name`", $debug, __FILE__, __LINE__);
			if ($e != "")
				return array($e);
		}

		/* observation_surveys.instrument_id_2: this unique key was removed, because it stopped two subjects from
		   having a survey of the same instrument with the same start date. The upgrade never drops keys itself */
		$sqlstring = "select index_name from information_schema.statistics where table_schema = ? and table_name = 'observation_surveys' and index_name = 'instrument_id_2' and non_unique = 0 limit 1";
		$stmt = mysqli_prepare($linki, $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $database);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$database]);
		$row = $result ? mysqli_fetch_row($result) : null;
		mysqli_stmt_close($stmt);
		if ($row) {
			echo "Removing the unique key on <tt class='e'>observation_surveys</tt><br>";
			$e = SQLQuery("alter table `observation_surveys` drop index `instrument_id_2`", $debug, __FILE__, __LINE__);
			if ($e != "")
				return array($e);
		}

		/* new unique keys: adding one deletes duplicate rows, keeping the oldest. List them first */
		$uniquekeys = array(
			'data_dictionary' => array('datadict_id', array('project_id', 'datadict_varname')),
			'storage_tiers'   => array('storagetier_id', array('storage_configname')),
		);
		foreach ($uniquekeys as $table => list($idcol, $cols)) {
			$sqlstring = "select table_name from information_schema.tables where table_schema = ? and table_name = ?";
			$stmt = mysqli_prepare($linki, $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ss', $database, $table);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$database, $table]);
			$exists = ($result && (mysqli_num_rows($result) > 0));
			mysqli_stmt_close($stmt);
			if (!$exists) continue;

			/* identifiers come from the list above, not from user input. NULLs are never duplicates */
			$collist = "`" . implode("`, `", $cols) . "`";
			$notnull = "`" . implode("` is not null and `", $cols) . "` is not null";
			$result = MySQLiQuery("select $collist, group_concat(`$idcol` order by `$idcol`) ids from `$table` where $notnull group by $collist having count(*) > 1", __FILE__, __LINE__, true);
			if (is_array($result))
				return array($result['errormsg'] . " (" . $result['sql'] . ")");
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$ids = explode(",", $row['ids']);
				$keep = array_shift($ids);
				unset($row['ids']);
				echo "<span class='ui orange text'>Duplicate rows in <tt>$table</tt> for [" . htmlspecialchars(implode(", ", $row)) . "]: keeping $idcol $keep, " . ($debug ? "would delete " : "deleting ") . implode(", ", $ids) . "</span><br>";
			}
		}
		return array();
	}


	/* -------------------------------------------- */
	/* ------- SkipExistingIndexes ---------------- */
	/* -------------------------------------------- */
	/* changes an ALTER TABLE statement from the schema file so that indexes and foreign keys which
	   already exist are skipped, instead of being reported as errors */
	function SkipExistingIndexes($sql) {
		return str_replace(
			array("ALTER TABLE", "ADD UNIQUE KEY", "ADD PRIMARY KEY", "ADD FULLTEXT KEY", "ADD KEY", "FOREIGN KEY ("),
			array("ALTER IGNORE TABLE", "ADD UNIQUE KEY IF NOT EXISTS", "ADD PRIMARY KEY IF NOT EXISTS", "ADD FULLTEXT KEY IF NOT EXISTS", "ADD KEY IF NOT EXISTS", "FOREIGN KEY IF NOT EXISTS ("),
			$sql);
	}


	/* -------------------------------------------- */
	/* ------- UpgradeDatabase -------------------- */
	/* -------------------------------------------- */
	function UpgradeDatabase($linki, $database, $sqlfile, $rowlimit, $debug, $renameorphans) {
		?>
		<div class="ui message">
		<?
		
		if (!file_exists($sqlfile)) {
			echo "[$sqlfile] not found<br></div>";
			return array(array(), array("SQL file [$sqlfile] not found"));
		}

		/* validate the schema file before making any changes */
		$problems = ValidateSchemaFile($sqlfile);
		if (count($problems) > 0) {
			echo "Schema file <code>$sqlfile</code> failed validation. <b>No changes were made to the database</b><br></div>";
			return array(array(), $problems);
		}

		if (!mysqli_select_db($linki, $database)) {
			echo "Unable to select database [$database]<br></div>";
			return array(array(), array("Unable to select database [$database]"));
		}
		
		if ($rowlimit > 0) {
			echo "Tables with more than $rowlimit rows will not be upgraded<br>";
		}
		
		/* tables whose name was reused for a new design are renamed out of the way first, so the
		   schema below creates them fresh instead of altering the old table in place */
		list($replaced, $replaceerr) = ReplaceRedesignedTables($linki, $database, $debug);
		if (count($replaceerr) > 0) {
			echo "<b>Upgrade stopped before the schema was applied</b><br></div>";
			return array(array(), $replaceerr);
		}

		$ignoredtables = array();
		$schematables = array();
		$err = array();

		/* disable strict mode to prevent truncation errors. SESSION only; @@global would leave strict mode
		   off for every connection to the server until MariaDB restarts */
		$sqlstring = "SET SESSION sql_mode = ''";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__, true);

		/* convert old values and drop outdated keys before the schema is applied */
		$prepareerr = PrepareSchemaChanges($linki, $database, $debug);
		if (count($prepareerr) > 0) {
			echo "<b>Upgrade stopped before the schema was applied</b><br></div>";
			return array(array(), $prepareerr);
		}

		/* load the file, loop through the lines */
		$lines = file($sqlfile);
		$table = "";
		$tablerowcount = 0;
		$previouscol = "";
		$createtable = "";
		$tableexists = false;
		$indextable = "";
		$createindex = "";
		$lastline = false;
		$sqlstring = "";
		foreach ($lines as $line) {
			
			/* ignore any blank lines, comments, or anything **after** COMMIT; */
			$line = trim($line);
			if ((substr($line,0,2) == "--") || ($line == "") || ($lastline)) {
				continue;
			}
			
			/* check if it's the last line */
			if ($line == "COMMIT;") {
				$lastline = true;
			}
			
			/* create table section */
			if (substr($line,0,12) == "CREATE TABLE") {
				$table = ParseSchemaTableName($line);
				$schematables[] = $table;

				/* check if this table exists (exact match; SHOW TABLES LIKE treated _ as a wildcard) */
				$stmt = mysqli_prepare($linki, "select table_name from information_schema.tables where table_schema = ? and table_name = ?");
				mysqli_stmt_bind_param($stmt, 'ss', $database, $table);
				$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__);
				$exists = ($result && (mysqli_num_rows($result) > 0));
				mysqli_stmt_close($stmt);

				/* in debug mode a table to be replaced was not actually renamed. Treat it as missing so
				   the output shows the CREATE TABLE that a real upgrade would run */
				if (in_array($table, $replaced, true)) {
					$exists = false;
				}

				if ($exists) {
					$tableexists = true;
					/* get the table row count. $table is an identifier from the installer's schema file, so it can't be bound */
					$sqlstring = "select count(*) 'count' from `$table`";
					$result = MySQLiQuery($sqlstring, __FILE__, __LINE__, true);
					$row = is_array($result) ? null : mysqli_fetch_array($result, MYSQLI_ASSOC);
					$tablerowcount = intval($row['count'] ?? 0);
				}
				else {
					$tableexists = false;
					/* start putting together the create table statement */
					$createtable = $line;
				}
				$createindex = "";
				
				echo "Table <span class='e'>$table</span> - " . number_format($tablerowcount, 0) . " rows<br>";
				
			}
			
			/* table doesn't exist, so build the create table statement */
			if (($createtable != "") && ($createtable != $line)) {
				$createtable .= "$line\n";

				$createindex = "";
			}
			
			/* end of a create table */
			if (substr($line,0,9) == ") ENGINE=") {
				//echo "Done examining [$table]<br>";
				
				if (($tablerowcount >= $rowlimit) && ($rowlimit > 0)) {
					echo "Table <tt class='e'>$table</tt> has $tablerowcount rows. Skipping upgrade<br>";
					$ignoredtables[] = $table;
				}
				else {
					if ($createtable != "") {
						echo "Table <tt class='e'>$table</tt> did not exist, creating";
						echo "<tt><pre>$createtable</pre></tt>";
						
						/* create the table */
						$sqlstring = $createtable;
						$err[] = SQLQuery($sqlstring, $debug, __FILE__, __LINE__);
					}
				}
				
				$table = "";
				$tablerowcount = 0;
				$previouscol = "";
				$tableexists = false;
				$createtable = "";
				$createindex = "";
				$sqlstring = "";
			}
			
			/* regular column to be added/updated for the current table */
			if (($table != "") && ($createtable == "") && (substr($line,0,1) == "`")) {
				$parts = preg_split('/`/', $line);
				$column = trim($parts[1] ?? '');
				if (($tablerowcount >= $rowlimit) && ($rowlimit > 0)) {
					//echo "Table <tt class='e'>$table</tt> has $tablerowcount rows. Skipping upgrade<br>";
				}
				else {
					$properties = trim($parts[2] ?? '');
					$properties = rtrim($properties,",");
					
					$parts2 = explode(" ", $properties);
					$file_type = trim($parts2[0]);
					if (contains(strtolower($properties), "on update current_timestamp()")) {
						$file_type = $file_type . " on update current_timestamp()";
					}
					elseif (contains(strtolower($properties), "unsigned zerofill")) {
						$file_type = $file_type . " unsigned zerofill";
					}
					elseif (strtolower($parts2[1] ?? '') == "unsigned") {
						$file_type = $file_type . " unsigned";
					}
					elseif (strtolower($parts2[1] ?? '') == "binary") {
						$file_type = $file_type . " binary";
					}
					
					
					/* determine whether the schema definition requires NOT NULL */
					$file_notnull = (bool) preg_match('/\bNOT NULL\b/i', $properties);

					/* check if the column exists. $table/$column are identifiers from the installer's schema file (not user input).
					   Kept as SHOW COLUMNS because the Default comparison below depends on its format, which differs from information_schema */
					$sqlstringA = "show columns from `$table` where Field = '$column'";
					$resultA = MySQLiQuery($sqlstringA, __FILE__, __LINE__, true);
					if (is_array($resultA)) {
						$err[] = $resultA['errormsg'] . " (" . $resultA['sql'] . ")";
					}
					elseif (mysqli_num_rows($resultA) > 0) {
						$rowA = mysqli_fetch_array($resultA, MYSQLI_ASSOC);
						$type = $rowA['Type'];
						$key = $rowA['Key'];
						$null = $rowA['Null']; /* possible values YES, NO */
						$default = $rowA['Default']; /* possible values: anything, or NULL */
						$extra = $rowA['Extra']; /* possible values: on update current_timestamp() */
						
						/* figure out what the default value should look like, to compare it to the  */
						if (is_null($default)) {
							if ($null == "YES")
								$default = "DEFAULT NULL";
							else
								$default = "";
						}
						else
							if (is_numeric($default))
								$default = "DEFAULT $default";
							else
								if ($default == "current_timestamp()")
									$default = "DEFAULT $default";
								else
									$default = "DEFAULT '$default'";
						
						if (strtolower($extra) == "on update current_timestamp()") {
							$type = $type . " on update current_timestamp()";
						}
						
						/* check if the column is different — type, nullability, and default must all match */
						$db_notnull = ($null == "NO");
						if ( (($default == "") || (contains($properties, $default)) ) && (strtolower($file_type) == strtolower($type)) && ($file_notnull === $db_notnull) ) {
							//echo "Column <tt>$column</tt> is unchanged, skipping<br>";
						}
						else {

							echo "Column <tt>$column</tt> is different. Current [$type $null $default $extra] new [$file_type $properties]<br>";
							
							/* change the column if it already exists */
							$sqlstring = "alter ignore table `$table` change column if exists `$column` `$column` $properties";
							if ($previouscol != "") {
								$sqlstring .= " after `$previouscol`";
							}
							/* if there is an issue with this column, it will be an error, so no need to check warnings */
							$err[] = SQLQuery($sqlstring, $debug, __FILE__, __LINE__);

							echo " &nbsp; <tt style='font-size: smaller;'><i class='green check circle icon'></i> $column</tt> modified.<br>";
						}
					}
					else {
						/* add the column if it does not exist */
						$sqlstring = "alter table `$table` add column if not exists `$column` $properties";
						if ($previouscol != "") {
							$sqlstring .= " after `$previouscol`";
						}
						$err[] = SQLQuery($sqlstring, $debug, __FILE__, __LINE__);

						echo " &nbsp; Column <tt style='font-size: smaller;'><i class='green check circle icon'></i> $column</tt> added.<br>";
					}
				}
				
				$previouscol = $column;
				$createindex = "";
				$sqlstring = "";
			}
			
			/* create index section */
			if (substr($line,0,11) == "ALTER TABLE") {
				
				/* if we're here, we may be finishing an index and starting a new one, so create the previous index if there is one */
				if ($createindex != "") {
					
					$createindex = SkipExistingIndexes($createindex);
					
					/* run the create index */
					//echo "<tt span style='font-size: smaller;'><pre>$createindex</pre></tt>";
					$err[] = SQLQuery($createindex, $debug, __FILE__, __LINE__);
				}
				
				$indextable = str_replace("`", "", preg_split('/\s+/', $line)[2]);
				echo "<br>Index/autoincrement for table <span class='e'>$indextable</span>";
				$createindex = "$line\n";
			}
			else {
				/* build the create index statement */
				if (($createindex != "") && (!$lastline)) {
					$createindex .= "$line\n";
				}
			}
			
			/* this is the end of the file. If there are any tables to create, create them now */
			if (($lastline) && ($createtable != "")) {
				echo "Table [$table] did not exist, creating";
				echo "<tt span style='font-size: smaller;'><pre>$createtable</pre></tt>";
				$err[] = SQLQuery($createtable, $debug, __FILE__, __LINE__);
			}
			
			/* this is the end of the file. If there are any indexes/autoincrements to create, create them now */
			if (($lastline) && ($createindex != "")) {
				$createindex = SkipExistingIndexes($createindex);
				
				//echo "<tt span style='font-size: smaller;'><pre>$createindex</pre></tt>";
				$err[] = SQLQuery($createindex, $debug, __FILE__, __LINE__);
			}
		}
		
		/* find tables in the database that are not in the schema. Base tables only; views are never renamed */
		$result = MySQLiQuery("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'", __FILE__, __LINE__, true);
		$dbtables = array();
		if (!is_array($result)) {
			while ($row = mysqli_fetch_row($result)) {
				$dbtables[] = $row[0];
			}
		}

		/* modalities added on the Modalities admin page have a site-created <mod_code>_series table that is
		   not in the schema. Those belong to a registered modality, so they are not orphans */
		$modalitytables = array();
		$result = MySQLiQuery("select mod_code from modalities", __FILE__, __LINE__, true);
		if (!is_array($result)) {
			while ($row = mysqli_fetch_row($result)) {
				$modalitytables[] = strtolower($row[0]) . "_series";
			}
		}

		$orphans = array_diff($dbtables, $schematables, $modalitytables);
		if (count($orphans) > 0) {
			$toRename = array_values(array_filter($orphans, function($t) { return strpos($t, 'deprecated_') !== 0; }));
			$alreadyDeprecated = array_filter($orphans, function($t) { return strpos($t, 'deprecated_') === 0; });
			if (count($toRename) > 0) {
				echo "<br><b>Tables not in schema</b> (exist in database but not in <code>$sqlfile</code>)<br>";
				foreach ($toRename as $orphan) {
					echo "<tt>$orphan</tt><br>";
				}
				
				/* major releases can intentionally deprecate many tables, but many unmatched tables can also mean
				   the wrong database or schema file is being used. Warn, but let the rename go ahead */
				$maxorphans = 10;
				$manyorphans = (count($toRename) > $maxorphans) || (count($toRename) > 0.10 * count($dbtables));
				
				if ($manyorphans) {
					?>
					<div class="ui warning message">
						<i class="exclamation triangle icon"></i> <b><?=count($toRename)?> of <?=count($dbtables)?> tables are not in the schema</b> (more than <?=$maxorphans?> tables or 10% of the database).
						This is expected for a major release that deprecates many tables. Otherwise, check that the correct database and schema file are being used<?=($renameorphans ? ". The undo SQL is listed below." : " before renaming them.")?>
					</div>
					<?
				}
				
				if (!$renameorphans) {
					echo "<br>These tables were <b>not renamed</b>. To rename them to <tt>deprecated_*</tt>, run the database setup again with <i>Rename tables not in schema</i> checked<br>";
				}
				else {
					$undo = array();
					foreach ($toRename as $orphan) {
						$newname = "deprecated_$orphan";
						echo "Renaming <tt>$orphan</tt> to <tt>$newname</tt><br>";
						$e = SQLQuery("RENAME TABLE `$orphan` TO `$newname`", $debug, __FILE__, __LINE__);
						$err[] = $e;
						if ($e == "") {
							$undo[] = "RENAME TABLE `$newname` TO `$orphan`;";
						}
					}
					if ((count($undo) > 0) && (!$debug)) {
						echo "<br>To undo these renames, run the following SQL<pre>" . implode("\n", $undo) . "</pre>";
					}
				}
			}
			if (count($alreadyDeprecated) > 0) {
				echo "<br><b>Already-deprecated tables</b> (skipped)<br>";
				foreach ($alreadyDeprecated as $t) {
					echo "Skipping <tt>$t</tt> (already deprecated)<br>";
				}
			}
		}

		?>
		</div>
		<?

		return array(array_unique($ignoredtables), array_filter($err));
	}
?>

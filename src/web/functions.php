<?
 // ------------------------------------------------------------------------------
 // NiDB functions.php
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

	if (!defined("LEGIT_REQUEST")) die ("This page cannot be called directly.");
	
	require_once "Mail.php";
	require_once "Mail/mime.php";

	/* this file includes the global functions */
	
	/* -------------------------------------------- */
	/* ------- LoadConfig ------------------------- */
	/* -------------------------------------------- */
	// this function loads the config file into a GLOBAL variable called $cfg
	// ----------------------------------------------------------
	function LoadConfig(bool $quiet=false) {
		$file = "";
		$possiblefiles = array('/etc/nidb/nidb.cfg', 'nidb.cfg', '../nidb.cfg', '../programs/nidb.cfg', '../bin/nidb.cfg', '/home/nidb/programs/nidb.cfg', '/nidb/programs/nidb.cfg', '/nidb/nidb.cfg', '/nidb/bin/nidb.cfg');
		
		$found = false;
		foreach ($possiblefiles as $f) {
			if (file_exists($f)) {
				$found = true;
				$file = $f;
				break;
			}
		}
		
		if (!$found) {
			
			if (!$quiet) {
				?><b><tt>nidb.cfg</tt> not found</b><br>
				Perhaps you need to run the <a href="setup.php">setup</a>?
				Or - edit the <tt>nidb.cfg.sample</tt> file and rename it to <tt>nidb.cfg</tt>?<br>
				Or - check if <tt>nidb.cfg</tt> exists and is in one of the following locations<br>
				<ul>
				<?
					foreach ($possiblefiles as $file) {
						echo "<li>$file\n";
					}
				?>
				</ul>
				<?
			}
			
			return null;
		}
		$cfg['cfgpath'] = $file;

		if (file_exists('nidb-cluster.cfg')) {
			$cfg['clustercfgpath'] = 'nidb-cluster.cfg';
		}
		
		/* if the config file exists, parse it into an array */
		$lines = file($file);
		foreach ($lines as $line) {
			if ((substr($line,0,1) != '#') && (trim($line) != "")) {
				$parts = explode(' = ', trim($line), 2);
				if (count($parts) < 2) continue; /* malformed or valueless line */
				list($var, $value) = $parts;
				$var = str_replace(array('[',']'),'',$var);
				$cfg[$var] = $value;
			}
		}
		return $cfg;
	}
	
	
	/* -------------------------------------------- */
	/* ------- GetVariable ------------------------ */
	/* -------------------------------------------- */
	function GetVariable($var) {
		/* function to check for a global variable passed in by either GET or POST methods */
		if (isset($_POST[$var])) {
			if ($_POST[$var] != "")
				return $_POST[$var];
		}
		elseif (isset($_GET[$var])) {
			if ($_GET[$var] != "")
				return $_GET[$var];
		}
		else
			return NULL;
	}


	/* -------------------------------------------- */
	/* ------- GetSeriesTableName ----------------- */
	/* -------------------------------------------- */
	function GetSeriesTableName($modality) {
		$normalizedModality = strtolower($modality);
		if (!preg_match('/^[a-z0-9]+$/', $normalizedModality)) {
			return '';
		}

		return $normalizedModality . "_series";
	}


	/* -------------------------------------------- */
	/* ------- GetVariables ----------------------- */
	/* -------------------------------------------- */
	function GetVariables($var) {
	
		/* get all variables from POST that begin with $var */
		$postexists = false;
		foreach ($_POST as $key => $value) {
			if (preg_match("/^$var/", $key)) {
				$id = str_replace("$var-","",$key);
				$retvars[$id] = $_POST[$key];
				$postexists = true;
			}
		}

		/* get all variables from GET that begin with $var */
		$getexists = false;
		foreach ($_GET as $key => $value) {
			if (preg_match("/^$var/", $key)) {
				$id = str_replace("$var-","",$key);
				$retvars[$id] = $_GET[$key];
				$getexists = true;
			}
		}
		
		if ($postexists || $getexists)
			return $retvars;
		else
			return NULL;
		
	}
	
	
	/* -------------------------------------------- */
	/* ------- PrintVariable ---------------------- */
	/* -------------------------------------------- */
	function PrintVariable($v, $vname = 'Var') {
		echo "<pre>";
		echo "<b><u>$vname</u></b><br>";
		$v = str_replace("<", "&lt;", $v);
		$v = str_replace(">", "&gt;", $v);
		print_r($v);
		echo "</pre>";
	}


	/* -------------------------------------------- */
	/* ------- Debug ------------------------------ */
	/* -------------------------------------------- */
	function Debug($F, $L, $msg) {
		if (($GLOBALS['cfg']['debug'] ?? 0) == 1) {
		?>
		<tt style="color:#444; font-size:8pt"><b>[<?=htmlspecialchars((string)$F)?> @ line <?=(int)$L?>]</b> <?=htmlspecialchars((string)$msg, ENT_QUOTES | ENT_SUBSTITUTE)?></tt><br>
		<?
		}
	}


	/* -------------------------------------------- */
	/* ------- SendEmail -------------------------- */
	/* -------------------------------------------- */
	/* Send an HTML email through the SMTP server in the config ([emailserver], [emailport], and optionally
	   [emailusername]/[emailpassword] for servers that require a login). This is the only email sender;
	   the old Gmail sender (SendGmail) was removed. Returns 1 on success, 0 on failure. If $debug is set,
	   the message details and the result are displayed. If $usebcc is set, the recipient(s) are sent as
	   Bcc and the To header is the sending address */
	function SendEmail($to,$subject,$body,$debug,$usebcc=0) {
	
		$from = $GLOBALS['cfg']['emailfrom'];

		if ($usebcc) {
			$headers = array(
				'From' => $from,
				'To' => $from,
				'Subject' => $subject,
				'Bcc' => $to
			);
		}
		else {
			$headers = array(
				'From' => $from,
				'To' => $to,
				'Subject' => $subject
			);
		}

		/* wrap the body in an HTML page with the site footer. This must happen before the body is
		   MIME-encoded below, otherwise the wrapper is added as raw text around the encoded body */
		$body = "<html><body style=\"font-family: arial, helvetica, sans-serif\">" . $body . "<br><br><br><hr><small style='font-size:8pt; color: #666'>Email sent from " . $GLOBALS['cfg']['siteurl'] . ". If you received this email in error, please disregard it.<br><br>&copy; 2004-" . date("Y") . " " . $GLOBALS['cfg']['sitename'] . ", powered by NiDB http://github.com/gbook/nidb</small></body></html>";
		$htmlbody = $body;

		$mime = new Mail_mime(array('eol' => "\r\n", 'html_charset' => 'UTF-8', 'text_charset' => 'UTF-8', 'head_charset' => 'UTF-8'));
		$mime->setHTMLBody($body);
		$body = $mime->get();
		$headers = $mime->headers($headers);

		/* SMTP server from the config. A tls:// prefix is dropped (STARTTLS is used automatically when the
		   server offers it); an ssl:// prefix is kept for servers that use implicit SSL */
		$host = $GLOBALS['cfg']['emailserver'];
		if (substr($host,0,6) == "tls://")
			$host = substr($host, 6);
		$port = (int)($GLOBALS['cfg']['emailport'] ?? 0);
		if ($port <= 0)
			$port = 25;

		/* log in only if a username is configured (an internal relay usually doesn't need one) */
		$params = array('host' => $host, 'port' => $port, 'debug' => false, 'auth' => false);
		if (trim($GLOBALS['cfg']['emailusername'] ?? '') != '') {
			$params['auth'] = true;
			$params['username'] = $GLOBALS['cfg']['emailusername'];
			$params['password'] = $GLOBALS['cfg']['emailpassword'];
		}

		$smtp = Mail::factory('smtp', $params);
		$mail = $smtp->send($to, $headers, $body);

		$sent = !PEAR::isError($mail);

		if ($debug) {
			/* show the message as an email preview. The body is rendered in a sandboxed iframe
			   because it is a complete HTML document (and so its styles don't leak into the page) */
			?>
			<div class="ui segment" style="max-width: 800px; margin: 1em auto; text-align: left">
				<h4 class="ui header">
					<i class="envelope outline icon"></i>
					<div class="content">
						Test email
						<? if ($sent) { ?>
						<span class="ui small green label"><i class="check icon"></i> Sent</span>
						<? } else { ?>
						<span class="ui small red label"><i class="times icon"></i> Failed</span>
						<? } ?>
					</div>
				</h4>
				<? if (!$sent) { ?>
				<div class="ui small red message"><code><?=htmlspecialchars($mail->getMessage() . ' | ' . $mail->getUserInfo())?></code></div>
				<? } ?>
				<table class="ui very basic compact table" style="margin-bottom: 0">
					<tr>
						<td class="collapsing right aligned" style="color: #888">From</td>
						<td><?=htmlspecialchars($from)?></td>
					</tr>
					<tr>
						<td class="collapsing right aligned" style="color: #888">To</td>
						<td><?=htmlspecialchars($to)?></td>
					</tr>
					<tr>
						<td class="collapsing right aligned" style="color: #888">Server</td>
						<td><code><?=htmlspecialchars("$host:$port")?></code></td>
					</tr>
					<tr>
						<td class="collapsing right aligned" style="color: #888">Subject</td>
						<td><b><?=htmlspecialchars($subject)?></b></td>
					</tr>
				</table>
				<div class="ui divider"></div>
				<iframe sandbox="" srcdoc="<?=htmlspecialchars($htmlbody)?>" style="width: 100%; height: 220px; border: 1px solid #ddd; border-radius: 4px; background: #fff"></iframe>
			</div>
			<?
		}

		return $sent ? 1 : 0;
	}
	

	/* -------------------------------------------- */
	/* ------- FormatCountdown -------------------- */
	/* -------------------------------------------- */
	function FormatCountdown($diff) {
		$days = floor($diff/86400);
		$diff = $diff - ($days*86400);
		$hours = floor($diff/3600);
		$diff = $diff - ($hours*3600);
		$minutes = floor($diff/60);
		$diff = $diff - ($minutes*60);
		$seconds = number_format($diff,0);
		$time = "";
		if ($days > 0) { $time = $days . "d $hours" . "h $minutes" . "m $seconds" . "s"; }
		else {
			if ($hours > 0) { $time = $hours . "h $minutes" . "m $seconds" . "s"; }
			else {
				if ($minutes > 0) { $time = $minutes . "m $seconds" . "s"; }
				else {
					if ($seconds > 0) { $time = $seconds . "s"; }
					else { $time = "0"; }
				}
			}
		}

		return $time;
	}


	/* -------------------------------------------- */
	/* ------- MakeSQLList ------------------------ */
	/* -------------------------------------------- */
	function MakeSQLList($str) {
		$parts = preg_split('/[\^,;\'\s\t\n\f\r]+/', $str);
		foreach ($parts as $part) {
			$newparts[] = "'" . trim($part) . "'";
		}
		return implode2(",", $newparts);
	}


	/* -------------------------------------------- */
	/* ------- MakeSQLListFromArray --------------- */
	/* -------------------------------------------- */
	function MakeSQLListFromArray($parts) {
		$newparts = array();
		foreach ($parts as $part) {
			$newparts[] = "'" . mysqli_real_escape_string($GLOBALS['linki'], trim($part)) . "'";
		}
		return implode2(",", $newparts);
	}

	
	/* -------------------------------------------- */
	/* ------- PrintSQLTable ---------------------- */
	/* -------------------------------------------- */
	function PrintSQLTable($result,$url,$orderby,$size,$text=false) {
		$fields_num = mysqli_num_fields($result);
		$numrows = mysqli_num_rows($result);

		$fieldnames = array();
		
		if ($text) {
			// printing table headers
			
			for($i=0; $i<$fields_num; $i++)
			{
				$field = mysqli_fetch_field($result);
				$fieldnames[] = $field->name;
			}
			
			$table = array();
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$tablerow = array();
				foreach($fieldnames as $col) {
					$tablerow["$col"] = $row["$col"];
				}
				$table[] = $tablerow;
			}
			
			$renderer = new ArrayToTextTable($table);
			$renderer->showHeaders(true);
			$str = $renderer->render(true);
			
			/* reset the pointer so not to confuse any subsequent data access */
			mysqli_data_seek($result, 0);
			return $str;
		}
		else {
			?>
			<br>
			Displaying [<?=$numrows?>] rows<br><br>
			<table cellspacing="0" cellpadding="4" style="border-collapse:collapse; font-size:<?=$size?>pt; white-space:nowrap;">
				<tr>
			<?
			// printing table headers
			for($i=0; $i<$fields_num; $i++)
			{
				$field = mysqli_fetch_field($result);
				$fieldname = $field->name;
				?>
				<td style="border: 1px solid black; background-color: #DDDDDD; padding-left:5px; padding-right:5px; font-weight:bold"><a href="<?=$url?>&orderby=<?=$fieldname?>"><?=$fieldname?></td>
				<?
			}
			echo "</tr>\n";
			if (mysqli_num_rows($result) > 0) {
				// printing table rows
				while($row = mysqli_fetch_row($result))
				{
					echo "<tr>";

					// $row is array... foreach( .. ) puts every element
					// of $row to $cell variable
					foreach($row as $cell)
						echo "<td style='border: 1px solid #DDDDDD;'>$cell</td>";

					echo "</tr>\n";
				}
				echo "</table>";
				
				/* reset the pointer so not to confuse any subsequent data access */
				mysqli_data_seek($result, 0);
			}
			else {
				echo "</table>";
			}
		}
	}
	
	
	/* -------------------------------------------- */
	/* ------- SQL error handling ----------------- */
	/* -------------------------------------------- */
	/* A failed query always stops the page, on every PHP version (N38). PHP 8.1+ throws mysqli_sql_exception
	   on any failed connect, prepare, or query by default; this makes older versions do the same. An open
	   transaction is rolled back. The exception is setup.php, which calls mysqli_report(MYSQLI_REPORT_OFF)
	   so a schema upgrade can collect the errors and carry on */
	mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

	/* catches what MySQLiQuery()/MySQLiBoundQuery() can't: a failed mysqli_prepare() or mysqli_connect().
	   A page that has already set its own handler (api2.php) keeps it */
	if (set_exception_handler('SQLExceptionHandler') !== null)
		restore_exception_handler();

	function SQLExceptionHandler($e) {
		if (!($e instanceof mysqli_sql_exception))
			throw $e; /* not a database error: PHP reports it as usual */

		/* the SQL is only in the trace, which PHP can be set to leave out */
		$sqlstring = "(not available)";
		foreach ($e->getTrace() as $t) {
			if (in_array($t['function'] ?? '', array('mysqli_prepare', 'mysqli_query'), true) && is_string($t['args'][1] ?? null)) {
				$sqlstring = $t['args'][1];
				break;
			}
		}
		HandleSQLError($e->getFile(), $e->getLine(), $e->getMessage(), $sqlstring);
	}


	/* -------------------------------------------- */
	/* ------- HandleSQLError --------------------- */
	/* -------------------------------------------- */
	/* Records a failed query in the error_log table and the PHP log, emails it if [emailonerror] is set, and
	   shows it. Never include $_POST, $_GET, $_SESSION, $_SERVER, or bound values here: they hold passwords,
	   session IDs and PHI. The stored text is plain text; everything is escaped where it's displayed.
	   Ends the page, unless $continue is set */
	function HandleSQLError($file, $line, $error, $sqlstring, $continue=false) {
		$linki = $GLOBALS['linki'] ?? null;
		$connected = ($linki instanceof mysqli);

		$details = array(
			'Date' => date('r'),
			'File' => "$file (line $line)",
			'Error' => (string)$error,
			'SQL' => trim((string)$sqlstring),
			'Username' => (string)($GLOBALS['username'] ?? ''),
			'Page' => ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . basename($_SERVER['SCRIPT_NAME'] ?? '')
		);
		$text = "";
		$html = "";
		foreach ($details as $label => $value) {
			$text .= "$label: $value\n";
			$html .= "<b>$label:</b> <span style=\"white-space: pre-wrap; overflow-wrap: anywhere\">" . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE) . "</span><br>\n";
		}

		error_log("NiDB SQL error in $file line $line: " . preg_replace('/\s+/', ' ', (string)$error));

		/* undo a half-finished transaction first, otherwise the error_log row is lost with it */
		if ($connected) {
			try {
				if (!$continue) mysqli_rollback($linki);
				$stmt = mysqli_prepare($linki, "insert into error_log (error_hostname, error_type, error_source, error_module, error_date, error_message) values ('localhost', 'sql', 'web', ?, now(), ?)");
				if ($stmt) {
					$module = substr((string)$file, 0, 255);
					mysqli_stmt_bind_param($stmt, 'ss', $module, $text);
					mysqli_stmt_execute($stmt);
					mysqli_stmt_close($stmt);
				}
			}
			catch (Throwable $e) {
				error_log("NiDB: unable to store the SQL error in error_log");
			}
		}

		if (!empty($GLOBALS['cfg']['emailonerror'])) {
			try { SendEmail($GLOBALS['cfg']['adminemail'], "User encountered error in " . basename((string)$file), $html, 0); }
			catch (Throwable $e) { error_log("NiDB: unable to email the SQL error"); }
		}

		if (!$continue && !headers_sent())
			http_response_code(500);

		/* hide the details unless [hideerrors] is explicitly off. setup.php always shows them */
		if (!$continue && !empty($GLOBALS['cfg']['hideerrors'] ?? 1)) {
			?>
			<div style="border:1px solid red; background-color: #FFC; margin:10px; padding:10px; border-radius:5px; text-align: center"><b>Internal NiDB error.</b><br>The error has been recorded. Contact the administrator &lt;<?=htmlspecialchars($GLOBALS['cfg']['adminemail'] ?? '', ENT_QUOTES)?>&gt; if you can provide additional information that may have led to the error<br><br><img src="images/topmen.png"></div>
			<?
		}
		else {
			?>
			<div class="ui segment" style="border: 2px solid orange; text-align: left">
				<h2>SQL error</h2>
				<?=$html?>
			</div>
			<?
		}

		if (!$continue)
			exit(1);
	}


	/* -------------------------------------------- */
	/* ------- SQLErrorsContinue ------------------ */
	/* -------------------------------------------- */
	/* true if the page has turned mysqli exceptions off (only setup.php does) and handles errors itself */
	function SQLErrorsContinue() {
		return ((new mysqli_driver())->report_mode == MYSQLI_REPORT_OFF);
	}


	/* -------------------------------------------- */
	/* ------- MySQLiQuery ------------------------ */
	/* -------------------------------------------- */
	/* Runs a query that has no user input. A failed query ends the page, see HandleSQLError(). If $continue
	   is set, or in setup.php, it returns array('error' => 1, 'errormsg', 'sql') instead */
	function MySQLiQuery($sqlstring, $file, $line, $continue=false) {
		Debug($file, $line, "Running MySQL Query [$sqlstring]");

		$errormsg = "";
		try {
			$result = mysqli_query($GLOBALS['linki'], $sqlstring);
			if ($result === false) $errormsg = mysqli_error($GLOBALS['linki']);
		}
		catch (mysqli_sql_exception $e) {
			$result = false;
			$errormsg = $e->getMessage();
		}

		if ($result === false) {
			HandleSQLError($file, $line, $errormsg, $sqlstring, ($continue || SQLErrorsContinue()));
			return array('error' => 1, 'errormsg' => $errormsg, 'sql' => $sqlstring);
		}
		return $result;
	}


	/* -------------------------------------------- */
	/* ------- MySQLiBoundQuery ------------------- */
	/* -------------------------------------------- */
	/* Runs a prepared statement. A failed query ends the page, see HandleSQLError(); in setup.php it returns
	   null instead. $params is only used to show the values in debug mode; they are not logged */
	function MySQLiBoundQuery($stmt,$file,$line,$sqlstring="",$params=[]) {
		Debug($file, $line, "Running MySQL Query [" . DebugSQLBoundStatement($sqlstring, $params) . "]");

		/* mysqli_prepare() returned false. Only possible with exceptions turned off (setup.php) */
		if (!($stmt instanceof mysqli_stmt)) {
			HandleSQLError($file, $line, "Unable to prepare the query: " . mysqli_error($GLOBALS['linki']), $sqlstring, SQLErrorsContinue());
			return null;
		}

		try {
			if (mysqli_stmt_execute($stmt))
				return mysqli_stmt_get_result($stmt);
			$errormsg = mysqli_stmt_error($stmt);
		}
		catch (mysqli_sql_exception $e) {
			$errormsg = $e->getMessage();
		}
		HandleSQLError($file, $line, $errormsg, $sqlstring, SQLErrorsContinue());
		return null;
	}


	/* -------------------------------------------- */
	/* ------- DebugSQLBoundStatement ------------- */
	/* -------------------------------------------- */
	function DebugSQLBoundStatement($sqlstring,$params=[]) {
		/* substitute bound values into the query template for display only */
		$debugSql = $sqlstring;
		foreach ($params as $val) {
			$pos = strpos($debugSql, '?');
			if ($pos === false) break;
			if (is_null($val)) {
				$replacement = 'NULL';
			} elseif (is_int($val) || is_float($val)) {
				$replacement = (string)$val;
			} else {
				$str = (string)$val;
				$replacement = strlen($str) > 200
					? "'[" . strlen($str) . " bytes]'"
					: "'" . addslashes($str) . "'";
			}
			$debugSql = substr_replace($debugSql, $replacement, $pos, 1);
		}
		
		return $debugSql;
	}
	
	
	/* -------------------------------------------- */
	/* ------- GetUsernameFromID ------------------ */
	/* -------------------------------------------- */
	function GetUsernameFromID($id) {
		$id = (int)$id;
		$sqlstring = "select username from users where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($id));
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$name = $row['username'] ?? '';
		return $name;
	}
	
	
	/* -------------------------------------------- */
	/* ------- IsSecureRequest -------------------- */
	/* -------------------------------------------- */
	/* returns true if the browser sees this page as a secure context: HTTPS, or a localhost address.
	   The ALTCHA widget needs one (it uses WebCrypto), and the forms that use it send passwords and
	   reset links. X-Forwarded-Proto is accepted for HTTPS-terminating proxies; a client that fakes it
	   only breaks its own page */
	function IsSecureRequest() {
		$https = $_SERVER['HTTPS'] ?? '';
		if (($https != '') && (strtolower($https) != 'off')) {
			return true;
		}
		if (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') == 'https') {
			return true;
		}
		$host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
		$host = preg_replace('/:\d+$/', '', $host);
		return in_array($host, array('localhost', '127.0.0.1', '[::1]'), true);
	}


	/* -------------------------------------------- */
	/* ------- AltchaWidget ----------------------- */
	/* -------------------------------------------- */
	/* echoes an ALTCHA proof-of-work checkbox (scripts/altcha, self-hosted, no outside requests) for the
	   form named $form, and stores its challenge in the session. The browser finds the number n with
	   SHA-256(salt . n) = challenge (ALTCHA's "V1" challenge format) and submits it in the "altcha" field.
	   Each form has one challenge at a time; check it with AltchaVerify(). The session must be started */
	function AltchaWidget($form) {
		$maxnumber = 250000;
		$expires = time() + 1200; /* 20 minutes */

		if (empty($_SESSION['altchakey'])) {
			$_SESSION['altchakey'] = bin2hex(random_bytes(32));
		}
		$salt = bin2hex(random_bytes(12)) . "?expires=$expires";
		$number = random_int(0, $maxnumber);
		$challenge = hash('sha256', $salt . $number);
		$signature = hash_hmac('sha256', $challenge, $_SESSION['altchakey']);

		$_SESSION['altcha'][$form] = array('challenge' => $challenge, 'salt' => $salt, 'expires' => $expires);

		$json = json_encode(array('algorithm' => 'SHA-256', 'challenge' => $challenge, 'maxnumber' => $maxnumber, 'salt' => $salt, 'signature' => $signature));
		/* no footer or logo (they link to altcha.org); no interaction data collected */
		$config = json_encode(array('hideFooter' => true, 'hideLogo' => true, 'humanInteractionSignature' => false));
		?>
		<script type="module" src="scripts/altcha/altcha.min.js"></script>
		<altcha-widget name="altcha" challenge="<?=htmlspecialchars($json, ENT_QUOTES)?>" configuration="<?=htmlspecialchars($config, ENT_QUOTES)?>"></altcha-widget>
		<noscript><span style="color: red">JavaScript must be turned on to complete this form</span></noscript>
		<?
	}


	/* -------------------------------------------- */
	/* ------- AltchaVerify ----------------------- */
	/* -------------------------------------------- */
	/* returns true if $payload (the "altcha" form field) solves the challenge AltchaWidget() issued for
	   $form in this session. The challenge is used up by any check, right or wrong, so each one can be
	   tried only once and can't be replayed */
	function AltchaVerify($form, $payload) {
		$stored = $_SESSION['altcha'][$form] ?? null;
		unset($_SESSION['altcha'][$form]);

		if ((!is_array($stored)) || (!is_string($payload)) || ($payload == "") || (strlen($payload) > 4096)) {
			return false;
		}
		if (time() > (int)$stored['expires']) {
			return false;
		}

		$decoded = base64_decode($payload, true);
		$data = ($decoded === false) ? null : json_decode($decoded, true);
		if (!is_array($data)) {
			return false;
		}
		$algorithm = $data['algorithm'] ?? null;
		$challenge = $data['challenge'] ?? null;
		$number = $data['number'] ?? null;
		$salt = $data['salt'] ?? null;
		$signature = $data['signature'] ?? null;
		if (($algorithm !== 'SHA-256') || (!is_string($challenge)) || (!is_string($salt)) || (!is_string($signature)) || (!is_int($number)) || ($number < 0) || ($number > 250000)) {
			return false;
		}

		/* it must be this session's challenge for this form, unchanged, and the number must solve it */
		if ((!hash_equals($stored['challenge'], $challenge)) || (!hash_equals($stored['salt'], $salt))) {
			return false;
		}
		if (!hash_equals(hash_hmac('sha256', $stored['challenge'], (string)($_SESSION['altchakey'] ?? '')), $signature)) {
			return false;
		}
		return hash_equals($stored['challenge'], hash('sha256', $stored['salt'] . $number));
	}


	/* -------------------------------------------- */
	/* ------- CheckSignupDetails ----------------- */
	/* -------------------------------------------- */
	/* checks the details a person gives when they self-signup (signup.php) and when they verify their
	   address (v.php). Values should already be trimmed. Returns "" if they are OK, or an error message */
	function CheckSignupDetails($firstname, $midname, $lastname, $institution, $country) {
		$fields = array(
			array((string)$firstname, "First name", 50, true),
			array((string)$midname, "Middle name", 50, false),
			array((string)$lastname, "Last name", 50, true),
			array((string)$institution, "Institution", 100, true)
		);
		foreach ($fields as list($value, $label, $maxlen, $required)) {
			if (($required) && ($value == "")) {
				return "$label was blank";
			}
			/* no invalid UTF-8 or control characters (newlines, tabs, NUL); they have no place in a name and
			   could be used to forge lines in the emails these values appear in */
			if (($value != "") && ((!mb_check_encoding($value, 'UTF-8')) || (preg_match('/[\x00-\x1F\x7F]/', $value)))) {
				return "$label contains characters that are not allowed";
			}
			if (mb_strlen($value, 'UTF-8') > $maxlen) {
				return "$label is too long (maximum $maxlen characters)";
			}
		}
		if (!array_key_exists((string)$country, GetCountryList())) {
			return "Select a country";
		}
		return "";
	}


	/* -------------------------------------------- */
	/* ------- GetCountryList --------------------- */
	/* -------------------------------------------- */
	/* returns the ISO 3166 code => name list used by the self-signup forms (signup.php, v.php). The
	   code is what is stored in user_country, and submitted values are checked against this list */
	function GetCountryList() {
		return array(
			"AF" => "Afghanistan",
			"AX" => "Åland Islands",
			"AL" => "Albania",
			"DZ" => "Algeria",
			"AS" => "American Samoa",
			"AD" => "Andorra",
			"AO" => "Angola",
			"AI" => "Anguilla",
			"AQ" => "Antarctica",
			"AG" => "Antigua and Barbuda",
			"AR" => "Argentina",
			"AM" => "Armenia",
			"AW" => "Aruba",
			"AU" => "Australia",
			"AT" => "Austria",
			"AZ" => "Azerbaijan",
			"BS" => "Bahamas",
			"BH" => "Bahrain",
			"BD" => "Bangladesh",
			"BB" => "Barbados",
			"BY" => "Belarus",
			"BE" => "Belgium",
			"BZ" => "Belize",
			"BJ" => "Benin",
			"BM" => "Bermuda",
			"BT" => "Bhutan",
			"BO" => "Bolivia",
			"BA" => "Bosnia and Herzegovina",
			"BW" => "Botswana",
			"BV" => "Bouvet Island",
			"BR" => "Brazil",
			"IO" => "British Indian Ocean Territory",
			"BN" => "Brunei Darussalam",
			"BG" => "Bulgaria",
			"BF" => "Burkina Faso",
			"BI" => "Burundi",
			"KH" => "Cambodia",
			"CM" => "Cameroon",
			"CA" => "Canada",
			"CV" => "Cape Verde",
			"KY" => "Cayman Islands",
			"CF" => "Central African Republic",
			"TD" => "Chad",
			"CL" => "Chile",
			"CN" => "China",
			"CX" => "Christmas Island",
			"CC" => "Cocos (Keeling) Islands",
			"CO" => "Colombia",
			"KM" => "Comoros",
			"CG" => "Congo",
			"CD" => "Congo, The Democratic Republic of The",
			"CK" => "Cook Islands",
			"CR" => "Costa Rica",
			"CI" => "Cote D'ivoire",
			"HR" => "Croatia",
			"CU" => "Cuba",
			"CY" => "Cyprus",
			"CZ" => "Czech Republic",
			"DK" => "Denmark",
			"DJ" => "Djibouti",
			"DM" => "Dominica",
			"DO" => "Dominican Republic",
			"EC" => "Ecuador",
			"EG" => "Egypt",
			"SV" => "El Salvador",
			"GQ" => "Equatorial Guinea",
			"ER" => "Eritrea",
			"EE" => "Estonia",
			"ET" => "Ethiopia",
			"FK" => "Falkland Islands (Malvinas)",
			"FO" => "Faroe Islands",
			"FJ" => "Fiji",
			"FI" => "Finland",
			"FR" => "France",
			"GF" => "French Guiana",
			"PF" => "French Polynesia",
			"TF" => "French Southern Territories",
			"GA" => "Gabon",
			"GM" => "Gambia",
			"GE" => "Georgia",
			"DE" => "Germany",
			"GH" => "Ghana",
			"GI" => "Gibraltar",
			"GR" => "Greece",
			"GL" => "Greenland",
			"GD" => "Grenada",
			"GP" => "Guadeloupe",
			"GU" => "Guam",
			"GT" => "Guatemala",
			"GG" => "Guernsey",
			"GN" => "Guinea",
			"GW" => "Guinea-bissau",
			"GY" => "Guyana",
			"HT" => "Haiti",
			"HM" => "Heard Island and Mcdonald Islands",
			"VA" => "Holy See (Vatican City State)",
			"HN" => "Honduras",
			"HK" => "Hong Kong",
			"HU" => "Hungary",
			"IS" => "Iceland",
			"IN" => "India",
			"ID" => "Indonesia",
			"IR" => "Iran, Islamic Republic of",
			"IQ" => "Iraq",
			"IE" => "Ireland",
			"IM" => "Isle of Man",
			"IL" => "Israel",
			"IT" => "Italy",
			"JM" => "Jamaica",
			"JP" => "Japan",
			"JE" => "Jersey",
			"JO" => "Jordan",
			"KZ" => "Kazakhstan",
			"KE" => "Kenya",
			"KI" => "Kiribati",
			"KP" => "Korea, Democratic People's Republic of",
			"KR" => "Korea, Republic of",
			"KW" => "Kuwait",
			"KG" => "Kyrgyzstan",
			"LA" => "Lao People's Democratic Republic",
			"LV" => "Latvia",
			"LB" => "Lebanon",
			"LS" => "Lesotho",
			"LR" => "Liberia",
			"LY" => "Libyan Arab Jamahiriya",
			"LI" => "Liechtenstein",
			"LT" => "Lithuania",
			"LU" => "Luxembourg",
			"MO" => "Macao",
			"MK" => "Macedonia, The Former Yugoslav Republic of",
			"MG" => "Madagascar",
			"MW" => "Malawi",
			"MY" => "Malaysia",
			"MV" => "Maldives",
			"ML" => "Mali",
			"MT" => "Malta",
			"MH" => "Marshall Islands",
			"MQ" => "Martinique",
			"MR" => "Mauritania",
			"MU" => "Mauritius",
			"YT" => "Mayotte",
			"MX" => "Mexico",
			"FM" => "Micronesia, Federated States of",
			"MD" => "Moldova, Republic of",
			"MC" => "Monaco",
			"MN" => "Mongolia",
			"ME" => "Montenegro",
			"MS" => "Montserrat",
			"MA" => "Morocco",
			"MZ" => "Mozambique",
			"MM" => "Myanmar",
			"NA" => "Namibia",
			"NR" => "Nauru",
			"NP" => "Nepal",
			"NL" => "Netherlands",
			"AN" => "Netherlands Antilles",
			"NC" => "New Caledonia",
			"NZ" => "New Zealand",
			"NI" => "Nicaragua",
			"NE" => "Niger",
			"NG" => "Nigeria",
			"NU" => "Niue",
			"NF" => "Norfolk Island",
			"MP" => "Northern Mariana Islands",
			"NO" => "Norway",
			"OM" => "Oman",
			"PK" => "Pakistan",
			"PW" => "Palau",
			"PS" => "Palestinian Territory, Occupied",
			"PA" => "Panama",
			"PG" => "Papua New Guinea",
			"PY" => "Paraguay",
			"PE" => "Peru",
			"PH" => "Philippines",
			"PN" => "Pitcairn",
			"PL" => "Poland",
			"PT" => "Portugal",
			"PR" => "Puerto Rico",
			"QA" => "Qatar",
			"RE" => "Reunion",
			"RO" => "Romania",
			"RU" => "Russian Federation",
			"RW" => "Rwanda",
			"SH" => "Saint Helena",
			"KN" => "Saint Kitts and Nevis",
			"LC" => "Saint Lucia",
			"PM" => "Saint Pierre and Miquelon",
			"VC" => "Saint Vincent and The Grenadines",
			"WS" => "Samoa",
			"SM" => "San Marino",
			"ST" => "Sao Tome and Principe",
			"SA" => "Saudi Arabia",
			"SN" => "Senegal",
			"RS" => "Serbia",
			"SC" => "Seychelles",
			"SL" => "Sierra Leone",
			"SG" => "Singapore",
			"SK" => "Slovakia",
			"SI" => "Slovenia",
			"SB" => "Solomon Islands",
			"SO" => "Somalia",
			"ZA" => "South Africa",
			"GS" => "South Georgia and The South Sandwich Islands",
			"ES" => "Spain",
			"LK" => "Sri Lanka",
			"SD" => "Sudan",
			"SR" => "Suriname",
			"SJ" => "Svalbard and Jan Mayen",
			"SZ" => "Swaziland",
			"SE" => "Sweden",
			"CH" => "Switzerland",
			"SY" => "Syrian Arab Republic",
			"TW" => "Taiwan, Province of China",
			"TJ" => "Tajikistan",
			"TZ" => "Tanzania, United Republic of",
			"TH" => "Thailand",
			"TL" => "Timor-leste",
			"TG" => "Togo",
			"TK" => "Tokelau",
			"TO" => "Tonga",
			"TT" => "Trinidad and Tobago",
			"TN" => "Tunisia",
			"TR" => "Turkey",
			"TM" => "Turkmenistan",
			"TC" => "Turks and Caicos Islands",
			"TV" => "Tuvalu",
			"UG" => "Uganda",
			"UA" => "Ukraine",
			"AE" => "United Arab Emirates",
			"GB" => "United Kingdom",
			"US" => "United States",
			"UM" => "United States Minor Outlying Islands",
			"UY" => "Uruguay",
			"UZ" => "Uzbekistan",
			"VU" => "Vanuatu",
			"VE" => "Venezuela",
			"VN" => "Viet Nam",
			"VG" => "Virgin Islands, British",
			"VI" => "Virgin Islands, U.S.",
			"WF" => "Wallis and Futuna",
			"EH" => "Western Sahara",
			"YE" => "Yemen",
			"ZM" => "Zambia",
			"ZW" => "Zimbabwe",
		);
	}


	/* -------------------------------------------- */
	/* ------- IsValidUsername -------------------- */
	/* -------------------------------------------- */
	/* returns true if $username may be used for a new or renamed account: 1-45 characters
	   (users.username is varchar(45)) of letters, digits and . _ @ + -  This covers ordinary
	   email addresses (the signup username) and NIS/CAS IDs, and keeps quotes, #, spaces and
	   other SQL/HTML metacharacters out of usernames (N51). Checked wherever a username is
	   created or changed; existing accounts are not re-checked at login. */
	function IsValidUsername($username) {
		return (is_string($username) && (preg_match('/^[A-Za-z0-9._@+-]{1,45}\z/', $username) === 1));
	}


	/* -------------------------------------------- */
	/* ------- isAdmin ---------------------------- */
	/* -------------------------------------------- */
	function isAdmin() {
		$username = (string)($GLOBALS['username'] ?? '');
		/* bound: usernames are email addresses, which may legally contain quotes (N51) */
		$sqlstring = "select user_isadmin from users where username = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $username);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
		$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		return (($row['user_isadmin'] ?? '') == "1");
	}


	/* -------------------------------------------- */
	/* ------- isSiteAdmin ------------------------ */
	/* -------------------------------------------- */
	function isSiteAdmin() {
		$username = (string)($GLOBALS['username'] ?? '');
		/* bound: usernames are email addresses, which may legally contain quotes (N51) */
		$sqlstring = "select user_issiteadmin from users where username = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $username);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
		$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		return (($row['user_issiteadmin'] ?? '') == "1");
	}


	/* -------------------------------------------- */
	/* ------- GetInstanceID ---------------------- */
	/* -------------------------------------------- */
	function GetInstanceID() {
		$username = (string)($GLOBALS['username'] ?? '');
		/* bound: usernames are email addresses, which may legally contain quotes (N51) */
		$sqlstring = "select user_instanceid from users where username = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $username);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
		$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		return $row['user_instanceid'] ?? '';
	}
	
	
	/* -------------------------------------------- */
	/* ------- GetInstanceName -------------------- */
	/* -------------------------------------------- */
	function GetInstanceName($id) {
		$id = (int)$id;
		$sqlstring = "select instance_name from instance where instance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($id));
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$n = $row['instance_name'] ?? '';
		return $n;
	}


	/* -------------------------------------------- */
	/* ------- GetProjectInfo --------------------- */
	/* -------------------------------------------- */
	function GetProjectInfo($projectRowID) {
		$sqlstring = "select * from projects where project_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $projectRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$projectRowID]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$p['instanceRowID'] = $row['instance_id'];
		$p['projectUID'] = $row['project_uid'];
		$p['useCustomID'] = $row['project_usecustomid'];
		$p['projectName'] = $row['project_name'];
		$p['projectAdmin'] = $row['project_admin'];
		$p['projectPI'] = $row['project_pi'];
		$p['projectCostCenter'] = $row['project_costcenter'];
		$p['projectStartDate'] = $row['project_startdate'];
		$p['projectEndDate'] = $row['project_enddate'];
		$p['projectIRBApprovalDate'] = $row['project_irbapprovaldate'];
		$p['projectStatus'] = $row['project_status'];
		$p['lastUpdate'] = $row['lastupdate'];
		
		return $p;
	}


	/* -------------------------------------------- */
	/* ------- ValidateDicomRequest --------------- */
	/* -------------------------------------------- */
	/* Checks the series exists, the current user has View Data on the series' project, and the
	   series directory is inside the archive. Returns [valid, message, path, seriesid, modality,
	   httpstatus, viewphi]. viewphi is the user's View PHI on the subject (subject information is global
	   to the subject). Used by dicom.php and series.php */
	function ValidateDicomRequest($seriesid, $modality) {
		$seriesid = (int)$seriesid;
		$modality = strtolower(trim($modality ?? ''));

		if ($seriesid < 1) {
			return array(false, "Invalid series ID", "", 0, "", 400, 0);
		}

		/* the modality is used in a table name, so it must have a <modality>_series table */
		$tablename = GetSeriesTableName($modality);
		if ($tablename == '') {
			return array(false, "Invalid modality", "", 0, "", 400, 0);
		}
		$sqlstring = "select table_name from information_schema.tables where table_schema = database() and table_name = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $tablename);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$tablename]);
		$tableexists = (mysqli_num_rows($result) > 0);
		mysqli_stmt_close($stmt);
		if (!$tableexists) {
			return array(false, "Invalid modality", "", 0, "", 400, 0);
		}

		$sqlstring = "select a.series_num, a.data_type, b.study_num, c.project_id, d.subject_id, d.uid from $tablename a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.$modality" . "series_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $seriesid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$seriesid]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		if (!$row) {
			return array(false, "Series not found", "", $seriesid, $modality, 404, 0);
		}

		/* raw imaging data requires View Data on the series' project. PHI alone does not give access */
		$projectid = (int)$row['project_id'];
		$perms = GetCurrentUserProjectPermissions(array($projectid));
		if (!GetPerm($perms, 'viewdata', $projectid)) {
			return array(false, "You do not have permissions to view this series", "", $seriesid, $modality, 403, 0);
		}

		/* subject demographics are global to the subject: View PHI on any of its projects */
		$sp = GetSubjectPermissions($row['subject_id']);
		$viewphi = $sp['viewphi'];

		$uid = trim($row['uid'] ?? '');
		$studynum = trim($row['study_num'] ?? '');
		$seriesnum = trim($row['series_num'] ?? '');
		$datatype = $row['data_type'] ?? '';
		if ($modality == "pr")
			$datatype = "dicom";
		if ($datatype == "")
			$datatype = $modality;
		if (($uid == '') || ($studynum == '') || ($seriesnum == '')) {
			return array(false, "DICOM path does not exist for this series", "", $seriesid, $modality, 404, 0);
		}

		$path = $GLOBALS['cfg']['archivedir'] . "/$uid/$studynum/$seriesnum/$datatype";
		$realpath = realpath($path);
		if (($realpath === false) || !is_dir($realpath)) {
			return array(false, "DICOM path does not exist for this series", "", $seriesid, $modality, 404, 0);
		}

		$archivepath = realpath($GLOBALS['cfg']['archivedir']);
		if (($archivepath === false) || (substr($realpath, 0, strlen($archivepath) + 1) !== $archivepath . "/")) {
			return array(false, "DICOM path is outside the archive directory", "", $seriesid, $modality, 400, 0);
		}

		return array(true, "", $realpath, $seriesid, $modality, 200, $viewphi);
	}

	
	/* -------------------------------------------- */
	/* ------- ValidatePipelineClusterFields ------ */
	/* -------------------------------------------- */
	/* checks a pipeline's submit host, submit host user, cluster user and queue. The backend puts these
	   on an ssh command line (see SubmitClusterJob() in nidb.cpp), so they are limited to the
	   characters a hostname, username or queue list needs. Blank values are allowed (the backend falls
	   back to the config defaults). Returns "" if valid, otherwise an error message (plain text) */
	function ValidatePipelineClusterFields($submithost, $submithostuser, $clusteruser, $queue) {
		$submithost = (string)$submithost;
		$submithostuser = (string)$submithostuser;
		$clusteruser = (string)$clusteruser;
		$queue = (string)$queue;

		if (($submithost != "") && ((strlen($submithost) > 255) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9.\-]*$/', $submithost)))
			return "Invalid submit host. Use letters, numbers, dots and dashes, starting with a letter or number";
		if (($submithostuser != "") && ((strlen($submithostuser) > 64) || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]*$/', $submithostuser)))
			return "Invalid submit host username. Use letters, numbers, underscores, dots and dashes, not starting with a dot or dash";
		if (($clusteruser != "") && ((strlen($clusteruser) > 64) || !preg_match('/^[A-Za-z0-9_][A-Za-z0-9_.\-]*$/', $clusteruser)))
			return "Invalid cluster username. Use letters, numbers, underscores, dots and dashes, not starting with a dot or dash";
		/* the backend drops spaces around commas and shell-quotes the queue, so SGE wildcards (*, ?, [], !) are allowed */
		$queue = preg_replace('/\s*,\s*/', ',', trim($queue));
		if (($queue != "") && ((strlen($queue) > 1024) || !preg_match('/^[A-Za-z0-9_*?\[!][A-Za-z0-9_.,@*?\[\]!\-]*$/', $queue)))
			return "Invalid queue. Use letters, numbers, underscores, dots, dashes, commas, @ and the wildcards * ? [ ] !, not starting with a dot, dash, comma or @";
		return "";
	}


	/* -------------------------------------------- */
	/* ------- GetDataPathFromSeriesID ------------ */
	/* -------------------------------------------- */
	function GetDataPathFromSeriesID($id, $modality) {
		$modality = strtolower($modality);
		
		if (($id <= 0) || ($id == "")) {
			return array("error - invalid ID","","","","");
		}
		if ($modality == "") {
			return array("error - blank modality","","","","");
		}
		/* the table name is built from the modality, so it must be a valid name */
		$seriestable = GetSeriesTableName($modality);
		if ($seriestable == "") {
			return array("error - invalid modality","","","","");
		}
		
		$id = (int)$id;
		$sqlstring = "select * from `$seriestable` a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.`$modality" . "series_id` = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$uid = $row['uid'];
		$studynum = $row['study_num'];
		$seriesnum = $row['series_num'];
		$subjectid = $row['subject_id'];
		$studyid = $row['study_id'];
		$datatype = $row['data_type'];
		if ($modality == "pr")
			$datatype = "dicom";
		if ($datatype == "") {
			$datatype = $modality;
		}
		
		$path = $GLOBALS['cfg']['archivedir'] . "/$uid/$studynum/$seriesnum/$datatype";
		$seriespath = $GLOBALS['cfg']['archivedir'] . "/$uid/$studynum/$seriesnum";
		$qapath = $GLOBALS['cfg']['archivedir'] . "/$uid/$studynum/$seriesnum/qa";
		return array($path, $seriespath, $qapath, $uid, $studynum, $studyid, $subjectid);
	}


	/* -------------------------------------------- */
	/* ------- GetDataPathFromStudyID ------------- */
	/* -------------------------------------------- */
	function GetDataPathFromStudyID($id) {
		$id = (int)$id;
		$sqlstring = "select * from studies b left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where b.study_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$uid = $row['uid'];
		$studynum = $row['study_num'];
		$subjectid = $row['subject_id'];
		$studyid = $row['study_id'];
		$modality = $row['study_modality'];
		
		$path = $GLOBALS['cfg']['archivedir'] . "/$uid/$studynum";
		return array($path, $uid, $studynum, $studyid, $subjectid, $modality);
	}


	/* -------------------------------------------- */
	/* ------- GetStudyInfo ----------------------- */
	/* -------------------------------------------- */
	function GetStudyInfo($id) {
		if ($id != "") {
			$id = (int)$id;
			$sqlstring = "select * from studies b left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id left join projects e on c.project_id = e.project_id where b.study_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $id);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			mysqli_stmt_close($stmt);
			$uid = $row['uid'];
			$studynum = $row['study_num'];
			$subjectid = $row['subject_id'];
			$studyid = $row['study_id'];
			$modality = $row['study_modality'];
			$type = $row['study_type'];
			$studydatetime = $row['study_datetime'];
			$enrollmentid = $row['enrollment_id'];
			$projectname = $row['project_name'];
			$projectid = $row['project_id'];
			
			$path = $GLOBALS['cfg']['archivedir'] . "/$uid/$studynum";
			return array($path, $uid, $studynum, $studyid, $subjectid, $modality, $type, $studydatetime, $enrollmentid, $projectname, $projectid);
		}
		else {
			echo "Invalid study_id<br>";
			return array("", "", -1, -1, "", "", "", -1, "", -1);
		}
	}


	/* -------------------------------------------- */
	/* ------- GetSeriesInfo ---------------------- */
	/* -------------------------------------------- */
	function GetSeriesInfo($id, $modality) {
		/* the table name is built from the modality, so it must be a valid name */
		$modality = strtolower($modality ?? '');
		$seriestable = GetSeriesTableName($modality);
		$row = null;
		if ($seriestable != "") {
			$id = (int)$id;
			$sqlstring = "select * from `$seriestable` a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id left join projects e on c.project_id = e.project_id where a.`$modality" . "series_id` = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $id);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			mysqli_stmt_close($stmt);
		}
		if (!$row) $row = array();
		$uid = $row['uid'];
		$seriesnum = $row['series_num'];
		$seriesdesc = $row['series_desc'];
		$imagetype = $row['image_type'];
		$seriessize = $row['series_size'];
		$numfiles = $row['numfiles'];
		$studynum = $row['study_num'];
		$subjectid = $row['subject_id'];
		$studyid = $row['study_id'];
		$modality = $row['study_modality'];
		$type = $row['study_type'];
		$studydatetime = $row['study_datetime'];
		$enrollmentid = $row['enrollment_id'];
		$projectname = $row['project_name'];
		$projectid = $row['project_id'];
		
		$path = $GLOBALS['cfg']['archivedir'] . "/$uid/$studynum";
		return array($path, $uid, $studynum, $seriesnum, $seriesdesc, $imagetype, $seriessize, $numfiles, $studyid, $subjectid, $modality, $type, $studydatetime, $enrollmentid, $projectname, $projectid);
	}


	/* -------------------------------------------- */
	/* ------- GetStudyAge ------------------------ */
	/* -------------------------------------------- */
	function GetStudyAge($dob, $studyage, $studydate) {
		
		//$studydate = str_replace(" ", "T", $studydate);

		# calculate study age
		if (($dobUnix = strtotime($dob)) === false) {
			//echo "Bad date/time format [$dob]<br>";
			$calculatedStudyAge = null;
		}
		else {
			if (($studyUnix = strtotime($studydate)) === false) {
				//echo "Bad date/time format [$studydate]<br>";
				$calculatedStudyAge = null;
			}
			else {
				$calculatedStudyAge = ($studyUnix - $dobUnix)/31536000;
				if (($calculatedStudyAge <= 0) || ($calculatedStudyAge > 150))
					$calculatedStudyAge = null;
			}
				
		}

		# check for valid stored study age
		if (($studyage > 0) && ($studyage < 150))
			$storedStudyAge = $studyage;
		else
			$storedStudyAge = null;
		
		return array($storedStudyAge, $calculatedStudyAge);
	}
	

	/* -------------------------------------------- */
	/* ------- GetEnrollmentInfo ------------------ */
	/* -------------------------------------------- */
	function GetEnrollmentInfo($id) {
		if ($id != "") {
			$id = (int)$id;
			$sqlstring = "select b.uid, a.subject_id, c.project_name, a.project_id from enrollment a left join subjects b on a.subject_id = b.subject_id left join projects c on a.project_id = c.project_id where a.enrollment_id = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'i', $id);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$id]);
			$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
			mysqli_stmt_close($stmt);
			$uid = $row['uid'] ?? '';
			$subjectid = (int)($row['subject_id'] ?? 0);
			$projectname = $row['project_name'] ?? '';
			$projectid = $row['project_id'] ?? '';

			/* get primary alternate ID */
			$sqlstring = "select altuid from subject_altuid where subject_id = ? and enrollment_id = ? and isprimary = 1";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ii', $subjectid, $id);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$subjectid, $id]);
			$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
			mysqli_stmt_close($stmt);
			$altuid = trim($row['altuid'] ?? '');
			//if ($altuid == "")
			//	$altuid = $uid;
			//echo "Primary alternate UID for [$uid] is [$altuid]<br>";
			
			return array($uid, $subjectid, $altuid, $projectname, $projectid);
		}
		else {
			return array("", -1, "", "", -1);
		}
	}


	/* -------------------------------------------- */
	/* ------- GetEnrollmentID -------------------- */
	/* -------------------------------------------- */
	function GetEnrollmentID($subjectRowID, $projectRowID) {
		$subjectRowID = (int)$subjectRowID;
		$projectRowID = (int)$projectRowID;
		
		$sqlstring = "select enrollment_id from enrollment where subject_id = ? and project_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $subjectRowID, $projectRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$subjectRowID, $projectRowID]);
		mysqli_stmt_close($stmt);
		
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$enrollmentRowID = $row['enrollment_id'];
		if ($enrollmentRowID == "") { $enrollmentRowID = 0; }
		
		return $enrollmentRowID;
	}


	/* -------------------------------------------- */
	/* ------- GetStudiesByEnrollmentID ----------- */
	/* -------------------------------------------- */
	function GetStudiesByEnrollmentID($enrollmentRowID) {
		$enrollmentRowID = (int)$enrollmentRowID;
		
		$sqlstring = "select study_id from studies where enrollment_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $enrollmentRowID);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentRowID]);
		mysqli_stmt_close($stmt);
		$studyids = array();
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$studyids[] = $row['study_id'];
		}
		
		return $studyids;
	}
	
	
	/* -------------------------------------------- */
	/* ------- GetAlternateUIDs ------------------- */
	/* -------------------------------------------- */
	function GetAlternateUIDs($subjectid, $enrollmentid) {

		//echo "<br><br>GetAlternateUIDs($subjectid, $enrollmentid)<br><br>";
		$altuids = array();
		
		if ($subjectid == "") {
			return $altuids;
		}
	
		/* need the type equality too because '' evaluates to 0... */
		/* values are bound as strings, matching the quoted literals this used to build */
		if ($enrollmentid === '') {
			$sqlstring = "select * from subject_altuid where subject_id = ? order by altuid";
			$params = array((string)$subjectid);
		}
		else {
			$sqlstring = "select * from subject_altuid where subject_id = ? and enrollment_id = ? order by altuid";
			$params = array((string)$subjectid, (string)$enrollmentid);
		}
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, str_repeat('s', count($params)), ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$altuid = trim($row['altuid']);
			
			if (($altuid != '') && (strtolower($altuid) != 'null')) {
				$isprimary = $row['isprimary'];
				if ($isprimary) {
					$altuids[] = '*'. $altuid;
				}
				else {
					$altuids[] = $altuid;
				}
			}
		}
		
		return $altuids;
	}


	/* -------------------------------------------- */
	/* ------- GetPrimaryProjectID ---------------- */
	/* -------------------------------------------- */
	function GetPrimaryProjectID($subjectid, $projectid) {
		if (!ValidID($subjectid,'Subject ID')) { return; }
		if (!ValidID($projectid,'Project ID')) { return; }
	
		//PrintVariable($subjectid);
		//PrintVariable($projectid);
		//if (($subjectid == "") || ($projectid == "")) {
		//	return "";
		//}
		
		$subjectid = (int)$subjectid;
		$projectid = (int)$projectid;
		$sqlstring = "select a.enrollment_id, b.uid, c.project_name from enrollment a left join subjects b on a.subject_id = b.subject_id left join projects c on a.project_id = c.project_id where a.subject_id = ? and a.project_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $subjectid, $projectid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($subjectid, $projectid));
		mysqli_stmt_close($stmt);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$enrollmentid = $row['enrollment_id'];
		$uid = $row['uid'];
		$projectname = $row['project_name'];
		if (mysqli_num_rows($result) > 1) {
			Notice("Subject [$uid] has more than one enrollment in the same project [$projectname]. Using the first enrollment to get the primary ID.");
		}
		elseif (mysqli_num_rows($result) == 1) {
			$enrollmentid = (int)$enrollmentid;
			$sqlstring = "select * from subject_altuid where subject_id = ? and enrollment_id = ? order by isprimary desc limit 1";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'ii', $subjectid, $enrollmentid);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($subjectid, $enrollmentid));
			mysqli_stmt_close($stmt);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			return $row['altuid'];
		}
		else
			return "";
	}

	
	/* -------------------------------------------- */
	/* ------- GetModalityList -------------------- */
	/* -------------------------------------------- */
	function GetModalityList($withdesc = false) {
		$sqlstring = "select * from modalities order by mod_desc";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$modalities[] = $row['mod_code'];
			$descriptions[] = $row['mod_code'];
		}
			
		if ($withdesc) {
			return array($modalities,$descriptions);
		}
		else {
			return $modalities;
		}
	}


	/* -------------------------------------------- */
	/* ------- GetClusterList --------------------- */
	/* -------------------------------------------- */
	function GetClusterList() {
		$sqlstring = "select * from compute_cluster order by cluster_name";
		$result = MySQLiQuery($sqlstring,__FILE__,__LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$clusterids[] = $row['computecluster_id'];
			$names[] = $row['cluster_name'];
			$descs[] = $row['cluster_desc'];
		}
			
		return array($clusterids, $names, $descs);
	}


	/* -------------------------------------------- */
	/* ------- IsNiDBModality --------------------- */
	/* -------------------------------------------- */
	function IsNiDBModality($modality) {
		$modality = (string)$modality;

		$valid = false;
		
		$sqlstring = "select * from modalities where mod_code = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $modality);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($modality));
		$found = (mysqli_num_rows($result) > 0);
		mysqli_stmt_close($stmt);
		if ($found) {
			/* information_schema instead of SHOW TABLES, which can't be prepared on all MariaDB versions */
			$like = strtolower($modality) . "%";
			$sqlstringA = "select table_name from information_schema.tables where table_schema = ? and table_name like ?";
			$db = (string)$GLOBALS['cfg']['mysqldatabase'];
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstringA);
			mysqli_stmt_bind_param($stmt, 'ss', $db, $like);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstringA, array($db, $like));
			if (mysqli_num_rows($result) > 0) {
				$valid = true;
			}
			mysqli_stmt_close($stmt);
		}
			
		return $valid;
	}

	
	/* -------------------------------------------- */
	/* ------- DisplayProjectSelectBox ------------ */
	/* -------------------------------------------- */
	/* display project <select> box with only projects
	   to which the user has permissions and belongs the
	   parent instance. Also highlight selected IDs.
	   width and height are in px
	*/
	function DisplayProjectSelectBox($currentinstanceonly, $varname, $idname, $classname, $multiselect, $selectedids, $width=350, $height=30, $required=false) {

		if (!is_array($selectedids))
			$selectedids = array($selectedids);
		
		if (in_array(0, $selectedids)) { $selected = "selected"; } else { $selected = ""; }
		
		if ($required)
			$required = "required";
		else
			$required = "";
		?>
		<select name="<?=$varname?>" class="<?=$classname?>" style="width:<?=$width?>px;height:<?=$height?>px" <? if ($multiselect) { echo "multiple"; } ?> <?=$required?>>
			<option value="0" <?=$selected?>>All Projects</option>
			<?
				/* bound: usernames are email addresses, which may legally contain quotes (N51) */
				$sessusername = (string)($_SESSION['username'] ?? '');
				if ($currentinstanceonly) {
					$sessinstanceid = (int)($_SESSION['instanceid'] ?? 0);
					$sqlstring = "select * from projects a left join user_project b on a.project_id = b.project_id where b.user_id = (select user_id from users where username = ?) and a.instance_id = ? order by project_name";
					$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
					mysqli_stmt_bind_param($stmt, 'si', $sessusername, $sessinstanceid);
					$params = [$sessusername, $sessinstanceid];
				}
				else {
					$sqlstring = "select * from projects a left join user_project b on a.project_id = b.project_id where b.user_id = (select user_id from users where username = ?) order by project_name";
					$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
					mysqli_stmt_bind_param($stmt, 's', $sessusername);
					$params = [$sessusername];
				}
				
				$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
				while ($result && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
					$project_id = $row['project_id'];
					$project_name = $row['project_name'];
					$project_costcenter = $row['project_costcenter'];
					if (in_array($project_id, $selectedids)) { $selected = "selected"; } else { $selected = ""; }
					?>
					<option value="<?=(int)$project_id?>" <?=$selected?>><?=htmlspecialchars($project_name ?? '')?> (<?=htmlspecialchars($project_costcenter ?? '')?>)</option>
					<?
				}
			?>
		</select><? if ($multiselect) { echo "<br><span class='tiny'>Ctrl + click to select multiple</span>"; } ?>
		<?
	}

	
	/* -------------------------------------------- */
	/* ------- implode2 --------------------------- */
	/* -------------------------------------------- */
	/* special implode which checks for empty array */
	function implode2($chr, $arr) {
		//$arr = array_filter($arr);
		if (is_null($arr))
			return "";
		
		if (!is_array($arr))
			return "";
		
		if (count($arr) > 1) {
			return implode($chr,$arr);
		}
		elseif (count($arr) == 1) {
			return $arr[0];
		}
		else {
			return "";
		}
		
	}

	
	/* -------------------------------------------- */
	/* ------- mysqli_real_escape_array ----------- */
	/* -------------------------------------------- */
	function mysqli_real_escape_array ($link, $a) {
		if (is_array($a)) {
			foreach ($a as $i => $val) {
				$a[$i] = mysqli_real_escape_string($link, $val);
			}
			return $a;
		}
		else {
			return mysqli_real_escape_string($GLOBALS['linki'], $a);
		}
	}
	
	
	/* -------------------------------------------- */
	/* ------- isInteger -------------------------- */
	/* -------------------------------------------- */
	function isInteger($input){
		return(ctype_digit(strval($input)));
	}


	/* -------------------------------------------- */
	/* ------- arraystats ------------------------- */
	/* -------------------------------------------- */
	function arraystats ($a) {
		$n = count($a);
		$min = min($a);
		$max = max($a);
		$mean = array_sum($a)/$n;
		$stdev = sd($a);
		
		return array($n, $min, $max, $mean, $stdev);
	}
	
	
	/* -------------------------------------------- */
	/* ------- ResetQA ---------------------------- */
	/* -------------------------------------------- */
	function ResetQA($seriesids) {
		
		if (is_array($seriesids)) {
			$seriesids = mysqli_real_escape_array($GLOBALS['linki'], $seriesids);
		}
		else {
			$seriesids = array(mysqli_real_escape_string($GLOBALS['linki'], $seriesids));
		}
		
		$errormsgs = array();
		$noticemsgs = array();
		
		foreach ($seriesids as $seriesid) {
			if ((is_numeric($seriesid)) && ($seriesid != "")) {
				/* delete from the mr_qa table (bound as a string, matching the numeric literal this used to build) */
				$seriesid = (string)$seriesid;
				$sqlstring = "delete from mr_qa where mrseries_id = ?";
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, 's', $seriesid);
				MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($seriesid));
				mysqli_stmt_close($stmt);
			}
			else {
				$errormsgs[] = "Invalid MR series ID";
			}
		}

		if (count($errormsgs) > 0) {
			$errormsg = "<ul>";
			foreach ($errormsgs as $m) {
				$errormsg .= "<li>" . $m;
			}
			$errormsg .= "</ul>";
			Error($errormsg);
		}
		
		if (count($noticemsgs) > 0) {
			$noticemsg = "<ul>";
			foreach ($noticemsgs as $m) {
				$noticemsg .= "<li>" . $m;
			}
			$noticemsg .= "</ul>";
			Notice($noticemsg);
		}
	}


	/* -------------------------------------------- */
	/* ------- ResetMRIQC ------------------------- */
	/* -------------------------------------------- */
	function ResetMRIQC($seriesids) {
		
		if (is_array($seriesids)) {
			$seriesids = mysqli_real_escape_array($GLOBALS['linki'], $seriesids);
		}
		else {
			$seriesids = array(mysqli_real_escape_string($GLOBALS['linki'], $seriesids));
		}
		
		$errormsgs = array();
		$noticemsgs = array();
		
		foreach ($seriesids as $seriesid) {
			if ((is_numeric($seriesid)) && ($seriesid != "")) {
				
				/* delete from the qc* tables */
				$seriesidstr = (string)$seriesid;
				$sqlstring = "select * from qc_moduleseries a left join qc_modules b on a.qcmodule_id = b.qcmodule_id where a.series_id = ? and a.modality = 'mr'";
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, 's', $seriesidstr);
				$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($seriesidstr));
				mysqli_stmt_close($stmt);
				while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
					$qcmoduleseriesid = $row['qcmoduleseries_id'];
					$modulename = $row['module_name'];

					if ($qcmoduleseriesid != "") {
						$qcmsid = (int)$qcmoduleseriesid;
						foreach (array("delete from qc_results where qcmoduleseries_id = ?", "delete from qc_moduleseries where qcmoduleseries_id = ?") as $sqlstringA) {
							$stmtA = mysqli_prepare($GLOBALS['linki'], $sqlstringA);
							mysqli_stmt_bind_param($stmtA, 'i', $qcmsid);
							MySQLiBoundQuery($stmtA, __FILE__, __LINE__, $sqlstringA, array($qcmsid));
							mysqli_stmt_close($stmtA);
						}
						
						/* delete the qa directory */
						list($path, $seriespath, $qapath, $uid, $studynum, $studyid, $subjectid) = GetDataPathFromSeriesID($seriesid,'mr');
						
						$qcpath = "$path/$modulename";
						if (($uid == "") || ($studynum == "") || ($studyid == "") || ($subjectid == "")) {
							$errormsgs[] = "Could not delete QA data. One of the following is blank uid[$uid] studynum[$studynum] studyid[$studyid] subjectid[$subjectid]";
						}
						else {
							/* check if the path is valid */
							if (file_exists($qcpath) && (strlen($qcpath) > 10)) {
								//$systemstring = "rm -rv $qcpath";
								$noticemsgs[] = "Deleted <code>$qcpath</code>";
							}
							else {
								$noticemsgs[] = "<code>$qcpath</code> does not exist";
							}
						}
						
						$noticemsgs[] = "QC deleted for seriesID [$qcmoduleseriesid]";
					}
					else {
						$errormsgs[] = "qcmoduleseries_id was blank";
					}
				}
			}
			else {
				$errormsgs[] = "Invalid MR series ID";
			}
		}

		if (count($errormsgs) > 0) {
			$errormsg = "<ul>";
			foreach ($errormsgs as $m) {
				$errormsg .= "<li>" . $m;
			}
			$errormsg .= "</ul>";
			Error($errormsg);
		}
		
		if (count($noticemsgs) > 0) {
			$noticemsg = "<ul>";
			foreach ($noticemsgs as $m) {
				$noticemsg .= "<li>" . $m;
			}
			$noticemsg .= "</ul>";
			Notice($noticemsg);
		}
	}

	
	/* -------------------------------------------- */
	/* ------- UpdateMostRecent ------------------- */
	/* -------------------------------------------- */
	function UpdateMostRecent($subjectid, $studyid, $projectid) {

		/* a blank/0/non-numeric id is stored as NULL. Compare as int: on PHP 8 a non-numeric string is no
		   longer == 0, and these values used to go into the SQL unquoted */
		$subjectid = ((int)$subjectid > 0) ? (int)$subjectid : null;
		$studyid = ((int)$studyid > 0) ? (int)$studyid : null;
		$projectid = ((int)$projectid > 0) ? (int)$projectid : null;
		
		/* get userid */
		$username = (string)($_SESSION['username'] ?? '');
		$sqlstring = "select user_id from users where username = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 's', $username);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($username));
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$userid = (int)($row['user_id'] ?? 0);
		if ($userid < 1) return;
		
		/* insert the new most recent entry */
		$sqlstring = "insert ignore into mostrecent (user_id, subject_id, study_id, project_id, mostrecent_date) values (?, ?, ?, ?, now())";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iiii', $userid, $subjectid, $studyid, $projectid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($userid, $subjectid, $studyid, $projectid));
		mysqli_stmt_close($stmt);
		
		/* delete rows other than the most recent 15 items */
		$sqlstring = "DELETE FROM `mostrecent` WHERE mostrecent_id NOT IN ( SELECT mostrecent_id FROM ( SELECT mostrecent_id FROM `mostrecent` where user_id = ? ORDER BY mostrecent_date DESC LIMIT 15) foo) and user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ii', $userid, $userid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($userid, $userid));
		mysqli_stmt_close($stmt);

	}

	
	/* -------------------------------------------- */
	/* ------- GetPerm ---------------------------- */
	/* -------------------------------------------- */
	/* Returns 1 if $perms (from GetCurrentUserProjectPermissions) grants $perm for $projectid. If
	   $projectid is blank/0, returns 1 if $perm is granted on any project in $perms. */
	function GetPerm($perms, $perm, $projectid = "") {
		if (!is_array($perms))
			return 0;

		$projectid = (int)$projectid;
		if ($projectid > 0) {
			return (($perms[$projectid][$perm] ?? 0) == 1) ? 1 : 0;
		}

		foreach ($perms as $pid => $p) {
			if (($p[$perm] ?? 0) == 1)
				return 1;
		}
		return 0;
	}


	/* -------------------------------------------- */
	/* ------- IsAdminUser ------------------------ */
	/* -------------------------------------------- */
	/* true if the current user is an admin or siteadmin. Admins have every permission on every project */
	function IsAdminUser() {
		return ((bool)($GLOBALS['isadmin'] ?? false) || (bool)($GLOBALS['issiteadmin'] ?? false));
	}


	/* -------------------------------------------- */
	/* ------- UserPermissionLabels --------------- */
	/* -------------------------------------------- */
	/* the values of the users.user_permissions set, in display order, with their labels */
	function UserPermissionLabels() {
		return array(
			'API_ACCESS' => 'API access',
			'CALENDAR' => 'Calendar',
			'PIPELINE' => 'Pipelines',
			'PACKAGES' => 'Packages',
			'ID_MAPPER' => 'ID mapper',
			'DOWNLOADS_ONLY' => 'Downloads ONLY'
		);
	}


	/* -------------------------------------------- */
	/* ------- HasUserPermission ------------------ */
	/* -------------------------------------------- */
	/* true if the current user has $perm (a users.user_permissions value) set. Checks the flag only:
	   callers decide whether admins bypass it. $GLOBALS['userpermissions'] is loaded on every page
	   by includes_php.php */
	function HasUserPermission($perm) {
		return in_array($perm, (array)($GLOBALS['userpermissions'] ?? array()), true);
	}


	/* -------------------------------------------- */
	/* ------- UserPermissionAllowed -------------- */
	/* -------------------------------------------- */
	/* true if the current user may use the feature behind user permission $perm (CALENDAR, PIPELINE,
	   PACKAGES, ID_MAPPER): the flag, or admin/site admin (admins bypass user permissions, decision
	   2026-12-16). Use it to hide menu items and links; pages call RequireUserPermission() */
	function UserPermissionAllowed($perm) {
		return (IsAdminUser() || HasUserPermission($perm));
	}


	/* -------------------------------------------- */
	/* ------- RequireUserPermission -------------- */
	/* -------------------------------------------- */
	/* page gate for a feature behind user permission $perm. Call right after menu.php: if the user
	   isn't allowed, shows an error, closes the page with the footer (unless $footer is false, for
	   popup pages without one), and stops */
	function RequireUserPermission($perm, $featurename, $footer = true) {
		if (UserPermissionAllowed($perm))
			return;
		Error("This account does not have access to " . htmlspecialchars($featurename));
		if ($footer)
			include("footer.php");
		exit(0);
	}


	/* -------------------------------------------- */
	/* ------- IsDownloadsOnlyUser ---------------- */
	/* -------------------------------------------- */
	/* true if the current user has the DOWNLOADS_ONLY user permission. Admins bypass user
	   permissions, so an admin is never downloads-only (decision 2026-12-16) */
	function IsDownloadsOnlyUser() {
		return (HasUserPermission('DOWNLOADS_ONLY') && !IsAdminUser());
	}


	/* -------------------------------------------- */
	/* ------- DownloadsOnlyAllowedPages ---------- */
	/* -------------------------------------------- */
	/* the only pages a DOWNLOADS_ONLY user may open (checked in includes_php.php). Login, logout and
	   signup don't need listing: those pages run without the login check ($nologin) */
	function DownloadsOnlyAllowedPages() {
		return array('publicdatasets.php', 'publicdownload.php', 'users.php');
	}


	/* -------------------------------------------- */
	/* ------- DownloadsOnlyHomePage -------------- */
	/* -------------------------------------------- */
	/* where a DOWNLOADS_ONLY user lands: Available Datasets, or My Account when public downloads are
	   turned off (users.php then explains that no datasets are available) */
	function DownloadsOnlyHomePage() {
		return (!empty($GLOBALS['cfg']['enablepublicdownloads'])) ? "publicdatasets.php" : "users.php";
	}


	/* -------------------------------------------- */
	/* ------- DownloadsOnlyRedirect -------------- */
	/* -------------------------------------------- */
	/* sends a DOWNLOADS_ONLY user to their home page and stops. Pages write some HTML before
	   includes_php.php, so fall back to a meta refresh if the headers were already sent */
	function DownloadsOnlyRedirect() {
		$target = DownloadsOnlyHomePage();
		if (!headers_sent())
			RedirectTo($target);
		?><meta http-equiv="refresh" content="0; url=<?=$target?>"><a href="<?=$target?>">Continue</a><?
		exit(0);
	}


	/* -------------------------------------------- */
	/* ------- CanUseAPI -------------------------- */
	/* -------------------------------------------- */
	/* true if the current user may use the key-based API (api2.php) and manage their own API key:
	   API_ACCESS, or admin/site admin (admins don't need the flag, decision 2026-12-16). api2.php
	   applies the same rule in SQL (APIUserAllowedSQL) */
	function CanUseAPI() {
		return (HasUserPermission('API_ACCESS') || IsAdminUser());
	}


	/* -------------------------------------------- */
	/* ------- IsAnyProjectAdmin ------------------ */
	/* -------------------------------------------- */
	/* true if the current user is project admin on at least one project */
	function IsAnyProjectAdmin() {
		$userid = (int)($_SESSION['userid'] ?? 0);
		if ($userid <= 0)
			return false;

		$sqlstring = "select 1 from user_project where user_id = ? and project_admin = 1 limit 1";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $userid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userid]);
		$found = (($result) && (mysqli_num_rows($result) > 0));
		mysqli_stmt_close($stmt);
		return $found;
	}


	/* -------------------------------------------- */
	/* ------- CanManagePipeline ------------------ */
	/* -------------------------------------------- */
	/* Pipeline-level changes (enable/disable, debug, ...) are allowed for the pipeline's owner and
	   admins/site admins only. Decision 2026-11-12 */
	function CanManagePipeline($pipelineid) {
		if (IsAdminUser())
			return true;

		$pipelineid = (int)$pipelineid;
		$userid = (int)($_SESSION['userid'] ?? 0);
		if (($pipelineid < 1) || ($userid < 1))
			return false;

		$sqlstring = "select pipeline_admin from pipelines where pipeline_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $pipelineid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$pipelineid]);
		$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);

		return ($row && ((int)$row['pipeline_admin'] == $userid));
	}


	/* -------------------------------------------- */
	/* ------- CheckAnalysisManagePerms ----------- */
	/* -------------------------------------------- */
	/* Pipelines and analyses are readable by everyone; changing an analysis (mark, rerun, delete, notes,
	   ...) is allowed for the pipeline's owner, admins and site admins, and project admins of the
	   analysed study's project (group analyses have no study, so only the owner or an admin). Decision
	   2026-11-12. True only if every ID exists and is allowed, so a request with one bad ID does nothing.
	   Used by analysis.php and ajaxapi.php (cluster.php grid) */
	function CheckAnalysisManagePerms($ids) {
		if (!is_array($ids) || count($ids) == 0)
			return false;
		if (IsAdminUser())
			return true;

		$placeholders = implode(',', array_fill(0, count($ids), '?'));
		$sqlstring = "select a.analysis_id, p.pipeline_admin, e.project_id from analysis a left join pipelines p on a.pipeline_id = p.pipeline_id left join studies s on a.study_id = s.study_id left join enrollment e on s.enrollment_id = e.enrollment_id where a.analysis_id in ($placeholders)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, str_repeat('i', count($ids)), ...$ids);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $ids);
		$rows = array();
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))
			$rows[] = $row;
		mysqli_stmt_close($stmt);

		if (count($rows) != count($ids))
			return false;

		$userid = (int)($_SESSION['userid'] ?? 0);
		$perms = GetCurrentUserProjectPermissions(array_filter(array_column($rows, 'project_id')));
		foreach ($rows as $row) {
			if (($userid > 0) && ((int)$row['pipeline_admin'] == $userid))
				continue;
			if (((int)$row['project_id'] > 0) && GetPerm($perms, 'projectadmin', $row['project_id']))
				continue;
			return false;
		}
		return true;
	}


	/* -------------------------------------------- */
	/* ------- GetCurrentUserProjectPermissions --- */
	/* -------------------------------------------- */
	/* Returns [projectid => [projectname, projectadmin, viewdata, viewphi, modifydata, modifyphi]] for
	   the current user. Data and PHI are independent permissions. Edit implies View within each
	   (modifydata -> viewdata, modifyphi -> viewphi), and project admins and site/system admins
	   have all permissions. Projects the user has no user_project row for are omitted. */
	function GetCurrentUserProjectPermissions($projectids) {
		$perms = array();

		if (!is_array($projectids))
			return $perms;

		$projectids = array_values(array_unique(array_filter(array_map('intval', $projectids))));
		if (count($projectids) == 0)
			return $perms;

		$placeholders = implode(',', array_fill(0, count($projectids), '?'));

		/* admins get every permission on every project */
		if (IsAdminUser()) {
			$sqlstring = "select project_id, project_name from projects where project_id in ($placeholders)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			$types = str_repeat('i', count($projectids));
			mysqli_stmt_bind_param($stmt, $types, ...$projectids);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $projectids);
			while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$perms[$row['project_id']] = array('projectname' => $row['project_name'], 'projectadmin' => 1, 'viewdata' => 1, 'viewphi' => 1, 'modifydata' => 1, 'modifyphi' => 1);
			}
			mysqli_stmt_close($stmt);
			return $perms;
		}

		$userid = (int)$_SESSION['userid'];
		$sqlstring = "select a.*, b.project_name from user_project a left join projects b on a.project_id = b.project_id where a.user_id = ? and a.project_id in ($placeholders)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		$params = array_merge(array($userid), $projectids);
		$types = str_repeat('i', count($params));
		mysqli_stmt_bind_param($stmt, $types, ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$projectid = $row['project_id'];
			$perms[$projectid]['projectname'] = $row['project_name'];
			$perms[$projectid]['projectadmin'] = GetMySQLTinyInt($row['project_admin']);
			$perms[$projectid]['viewdata'] = GetMySQLTinyInt($row['view_data']);
			$perms[$projectid]['viewphi'] = GetMySQLTinyInt($row['view_phi']);
			$perms[$projectid]['modifydata'] = GetMySQLTinyInt($row['write_data']);
			$perms[$projectid]['modifyphi'] = GetMySQLTinyInt($row['write_phi']);

			/* fill in the implied permissions. Data and PHI are independent; Edit implies View */
			if ($perms[$projectid]['projectadmin']) {
				$perms[$projectid]['modifyphi'] = 1;
				$perms[$projectid]['viewphi'] = 1;
				$perms[$projectid]['modifydata'] = 1;
				$perms[$projectid]['viewdata'] = 1;
			}
			if ($perms[$projectid]['modifyphi']) {
				$perms[$projectid]['viewphi'] = 1;
			}
			if ($perms[$projectid]['modifydata']) {
				$perms[$projectid]['viewdata'] = 1;
			}
		}
		mysqli_stmt_close($stmt);

		return $perms;
	}


	/* -------------------------------------------- */
	/* ------- GetSubjectPermissions -------------- */
	/* -------------------------------------------- */
	/* Subject-level permissions for the current user. Subject information (demographics/PHI) is global
	   to the subject, so View/Edit PHI on any project the subject is enrolled in applies to the subject.
	   Data permissions are per-project; use GetPerm($sp['projects'], 'viewdata', $projectid) for those.
	   The subject-level viewdata/modifydata flags mean "on at least one of the subject's projects".
	     hasaccess - may see non-PHI subject information (sex, IDs, tags, family, enrollments). Users
	                 without it may only see the subject's UID
	     canedit   - may edit non-PHI subject information */
	function GetSubjectPermissions($subjectid) {
		$subjectid = (int)$subjectid;
		$sp = array('isadmin' => IsAdminUser(), 'projectids' => array(), 'projects' => array(), 'viewphi' => 0, 'modifyphi' => 0, 'viewdata' => 0, 'modifydata' => 0, 'hasaccess' => 0, 'canedit' => 0);

		$sqlstring = "select distinct project_id from enrollment where subject_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $subjectid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$subjectid]);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			if ($row['project_id'] > 0)
				$sp['projectids'][] = $row['project_id'];
		}
		mysqli_stmt_close($stmt);

		$sp['projects'] = GetCurrentUserProjectPermissions($sp['projectids']);
		foreach (array('viewphi', 'modifyphi', 'viewdata', 'modifydata') as $perm) {
			$sp[$perm] = ($sp['isadmin'] || GetPerm($sp['projects'], $perm)) ? 1 : 0;
		}
		$sp['hasaccess'] = ($sp['viewphi'] || $sp['viewdata']) ? 1 : 0;
		$sp['canedit'] = ($sp['modifyphi'] || $sp['modifydata']) ? 1 : 0;

		return $sp;
	}


	/* -------------------------------------------- */
	/* ------- GetEnrollment ---------------------- */
	/* -------------------------------------------- */
	/* returns the enrollment row (enrollment_id, subject_id, project_id), or null if it doesn't exist */
	function GetEnrollment($enrollmentid) {
		$enrollmentid = (int)$enrollmentid;
		$sqlstring = "select enrollment_id, subject_id, project_id from enrollment where enrollment_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $enrollmentid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$enrollmentid]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		return $row ? $row : null;
	}


	/* -------------------------------------------- */
	/* ------- IsProjectMember -------------------- */
	/* -------------------------------------------- */
	/* true if $perms (from GetCurrentUserProjectPermissions) grants any permission on $projectid. Used
	   for project definitions that aren't subject data (instruments, the project checklist) */
	function IsProjectMember($perms, $projectid) {
		foreach (array('projectadmin', 'viewdata', 'viewphi', 'modifydata', 'modifyphi') as $perm) {
			if (GetPerm($perms, $perm, $projectid))
				return true;
		}
		return false;
	}


	/* -------------------------------------------- */
	/* ------- NoViewPermission ------------------- */
	/* -------------------------------------------- */
	/* Placeholder shown in place of a value the user does not have permission to see. The label
	   for the value should still be displayed */
	function NoViewPermission($text = "no view permissions") {
		return "<span class='noviewperm' style='display: inline-block; background-color: #e8e8e8; color: #888; font-size: 7pt; line-height: 1.6; padding: 0px 6px; border-radius: 3px; white-space: nowrap'>$text</span>";
	}


	/* -------------------------------------------- */
	/* ------- DisplayPermissions ----------------- */
	/* -------------------------------------------- */
	function DisplayPermissions($perms) {
		
		$msg = "";
		if (count($perms) > 0) {
			foreach ($perms as $projectid => $data) {
				$admin = $data['projectadmin'];
				$projectname = htmlspecialchars($data['projectname'] ?? '');
				$viewdata = $perms[$projectid]['viewdata'];
				$viewphi = $perms[$projectid]['viewphi'];
				$modifydata = $perms[$projectid]['modifydata'];
				$modifyphi = $perms[$projectid]['modifyphi'];
				
				if ($admin) { $admin = "Admin"; }
				if ($modifyphi) { $modifyphi = "Edit PHI &amp; Demographics"; }
				if ($modifydata) { $modifydata = "Edit Data"; }
				if ($viewphi) { $viewphi = "View PHI &amp; Demographics"; }
				if ($viewdata) { $viewdata = "View Data"; }
				
				if (($admin == '') && ($modifyphi == '') && ($modifydata == '') && ($viewphi == '') && ($viewdata == '')) {
					$msg .= "<div class='item'>No permissions to access $projectname</div>";
				}
				else {
					$msg .= "<div class='item'><b>$projectname</b>";
					
					if ($admin != '')
						$msg .= " <div class='ui mini red label'>$admin</div> ";
					if ($modifyphi != '')
						$msg .= " <div class='ui mini blue label'>$modifyphi</div> ";
					if ($viewphi != '')
						$msg .= " <div class='ui mini blue label'>$viewphi</div> ";
					if ($modifydata != '')
						$msg .= " <div class='ui mini blue label'>$modifydata</div> ";
					if ($viewdata != '')
						$msg .= " <div class='ui mini blue label'>$viewdata</div> ";
					
					$msg .= "</div>";
				}
			}
			
			?>
			<div class="ui accordion">
				<div class="title">
					<span style="font-size: smaller; color: gray"><i class="dropdown icon"></i>Your access permissions for this subject</span>
				</div>
				<div class="content">
					<div class="ui list">
					<?=$msg?>
					</div>
				</div>
			</div>
			<?
		}
	}
	

	/* -------------------------------------------- */
	/* ------- ValidID ---------------------------- */
	/* -------------------------------------------- */
	function ValidID($var, $varname="") {
		if (isInteger($var) && ($var >= 0)) {
			return 1;
		}
		else {
			if (trim($varname) != "") {
				Error("Invalid ID", "ID value [$var], named [$varname], was not valid");
			}
			
			return 0;
		}
	}


	/* -------------------------------------------- */
	/* ------- GetMySQLTinyInt -------------------- */
	/* -------------------------------------------- */
	function GetMySQLTinyInt($var) {
		return (int)filter_var($var, FILTER_VALIDATE_BOOLEAN);
	}


	/* -------------------------------------------- */
	/* ------- HumanReadableFilesize -------------- */
	/* -------------------------------------------- */
	function HumanReadableFilesize($size) {
		$mod = 1024;
	 
		$units = explode(' ','B KB MB GB TB PB');
		for ($i = 0; $size > $mod; $i++) {
			$size /= $mod;
		}
	 
		$size += 0.0;
		return number_format($size, 1) . '&nbsp;' . $units[$i];
	}

	
	/* -------------------------------------------- */
	/* ------- SendPasswordResetLink -------------- */
	/* -------------------------------------------- */
	/* emails a one-time link (signup.php?a=reset) that lets the user choose a new password. The token
	   is random, only its SHA-256 is stored, and it expires in 1 hour. Issuing a new link replaces any
	   earlier one. The current password keeps working until the link is used. $byadmin changes the
	   wording of the email. The link is only accepted for enabled Standard accounts (see
	   GetResetUserID() in signup.php). Returns true if the email was sent; if it wasn't, the token is
	   cleared again */
	function SendPasswordResetLink($userid, $to, $byadmin=false) {
		$userid = (int)$userid;

		$token = bin2hex(random_bytes(32));
		$tokenhash = hash('sha256', $token);

		$sqlstring = "update users set user_resettoken = ?, user_resetexpires = date_add(now(), interval 1 hour) where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'si', $tokenhash, $userid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, ['[token]', $userid]);
		mysqli_stmt_close($stmt);

		$siteurl = $GLOBALS['cfg']['siteurl'];
		$url = "$siteurl/signup.php?a=reset&k=$token";
		if ($byadmin)
			$body = "An administrator has sent you a link to set a new password for your NiDB account on " . htmlspecialchars($siteurl) . "<br><br>To choose a new password, open the link below within 1 hour. It can only be used once.<br><br><a href=\"" . htmlspecialchars($url) . "\">" . htmlspecialchars($url) . "</a><br><br>If the link expires, use the \"Forgot password\" option on the login page, or contact your administrator.";
		else
			$body = "A password reset was requested for your NiDB account on " . htmlspecialchars($siteurl) . "<br><br>To choose a new password, open the link below within 1 hour. It can only be used once.<br><br><a href=\"" . htmlspecialchars($url) . "\">" . htmlspecialchars($url) . "</a><br><br>If you did not request this, you can ignore this email. Your password has not been changed.";

		if (SendEmail($to, 'NiDB password reset', $body, 0))
			return true;

		/* the link never reached the user, so don't leave a live token behind */
		$sqlstring = "update users set user_resettoken = null, user_resetexpires = null where user_id = ? and user_resettoken = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'is', $userid, $tokenhash);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userid, '[token]']);
		mysqli_stmt_close($stmt);

		return false;
	}


	/* -------------------------------------------- */
	/* ------- GenerateRandomString --------------- */
	/* -------------------------------------------- */
	/* returns $length random characters from [A-Za-z0-9_]. Used for temp file and table names, so
	   it uses random_int() (a CSPRNG) rather than rand(), which is predictable */
	function GenerateRandomString($length)
	{
		$chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz1234567890_';
		$max = strlen($chars) - 1;
		$string = '';
		for ($i = 0; $i < $length; $i++) {
			$string .= $chars[random_int(0, $max)];
		}

		return $string;
	}


	/* -------------------------------------------- */
	/* ------- PrintSQL --------------------------- */
	/* -------------------------------------------- */
	function PrintSQL($sql) {
		?>
		<div class="ui blue segment">
		<?
		echo getFormattedSQL($sql);
		?>
		</div>
		<?
	}
	
	
	/* -------------------------------------------- */
	/* ------- getFormattedSQL -------------------- */
	/* -------------------------------------------- */
	function getFormattedSQL($sql_raw)
	{
		if( empty($sql_raw) || !is_string($sql_raw) ) {
			return false;
		}

		$sql_reserved_all = array (
		'ACCESSIBLE', 'ACTION', 'ADD', 'AFTER', 'AGAINST', 'AGGREGATE', 'ALGORITHM', 'ALL', 'ALTER', 'ANALYSE', 'ANALYZE', 'AND', 'AS', 'ASC',
		'AUTOCOMMIT', 'AUTO_INCREMENT', 'AVG_ROW_LENGTH', 'BACKUP', 'BEGIN', 'BETWEEN', 'BINLOG', 'BOTH', 'BY', 'CASCADE', 'CASE', 'CHANGE', 'CHANGED',
		'CHARSET', 'CHECK', 'CHECKSUM', 'COLLATE', 'COLLATION', 'COLUMN', 'COLUMNS', 'COMMENT', 'COMMIT', 'COMMITTED', 'COMPRESSED', 'CONCURRENT', 
		'CONSTRAINT', 'CONTAINS', 'CONVERT', 'CREATE', 'CROSS', 'CURRENT_TIMESTAMP', 'DATABASE', 'DATABASES', 'DAY', 'DAY_HOUR', 'DAY_MINUTE', 
		'DAY_SECOND', 'DEFINER', 'DELAYED', 'DELAY_KEY_WRITE', 'DELETE', 'DESC', 'DESCRIBE', 'DETERMINISTIC', 'DISTINCT', 'DISTINCTROW', 'DIV',
		'DO', 'DROP', 'DUMPFILE', 'DUPLICATE', 'DYNAMIC', 'ELSE', 'ENCLOSED', 'END', 'ENGINE', 'ENGINES', 'ESCAPE', 'ESCAPED', 'EVENTS', 'EXECUTE',
		'EXISTS', 'EXPLAIN', 'EXTENDED', 'FAST', 'FIELDS', 'FILE', 'FIRST', 'FIXED', 'FLUSH', 'FOR', 'FORCE', 'FOREIGN', 'FROM', 'FULL', 'FULLTEXT',
		'FUNCTION', 'GEMINI', 'GEMINI_SPIN_RETRIES', 'GLOBAL', 'GRANT', 'GRANTS', 'GROUP', 'HAVING', 'HEAP', 'HIGH_PRIORITY', 'HOSTS', 'HOUR', 'HOUR_MINUTE',
		'HOUR_SECOND', 'IDENTIFIED', 'IF', 'IGNORE', 'IN', 'INDEX', 'INDEXES', 'INFILE', 'INNER', 'INSERT', 'INSERT_ID', 'INSERT_METHOD', 'INTERVAL',
		'INTO', 'INVOKER', 'IS', 'ISOLATION', 'JOIN', 'KEY', 'KEYS', 'KILL', 'LAST_INSERT_ID', 'LEADING', 'LEFT', 'LEVEL', 'LIKE', 'LIMIT', 'LINEAR',               
		'LINES', 'LOAD', 'LOCAL', 'LOCK', 'LOCKS', 'LOGS', 'LOW_PRIORITY', 'MARIA', 'MASTER', 'MASTER_CONNECT_RETRY', 'MASTER_HOST', 'MASTER_LOG_FILE',
		'MASTER_LOG_POS', 'MASTER_PASSWORD', 'MASTER_PORT', 'MASTER_USER', 'MATCH', 'MAX_CONNECTIONS_PER_HOUR', 'MAX_QUERIES_PER_HOUR',
		'MAX_ROWS', 'MAX_UPDATES_PER_HOUR', 'MAX_USER_CONNECTIONS', 'MEDIUM', 'MERGE', 'MINUTE', 'MINUTE_SECOND', 'MIN_ROWS', 'MODE', 'MODIFY',
		'MONTH', 'MRG_MYISAM', 'MYISAM', 'NAMES', 'NATURAL', 'NOT', 'NULL', 'OFFSET', 'ON', 'OPEN', 'OPTIMIZE', 'OPTION', 'OPTIONALLY', 'OR',
		'ORDER', 'OUTER', 'OUTFILE', 'PACK_KEYS', 'PAGE', 'PARTIAL', 'PARTITION', 'PARTITIONS', 'PASSWORD', 'PRIMARY', 'PRIVILEGES', 'PROCEDURE',
		'PROCESS', 'PROCESSLIST', 'PURGE', 'QUICK', 'RAID0', 'RAID_CHUNKS', 'RAID_CHUNKSIZE', 'RAID_TYPE', 'RANGE', 'READ', 'READ_ONLY',            
		'READ_WRITE', 'REFERENCES', 'REGEXP', 'RELOAD', 'RENAME', 'REPAIR', 'REPEATABLE', 'REPLACE', 'REPLICATION', 'RESET', 'RESTORE', 'RESTRICT',
		'RETURN', 'RETURNS', 'REVOKE', 'RIGHT', 'RLIKE', 'ROLLBACK', 'ROW', 'ROWS', 'ROW_FORMAT', 'SECOND', 'SECURITY', 'SELECT', 'SEPARATOR',
		'SERIALIZABLE', 'SESSION', 'SET', 'SHARE', 'SHOW', 'SHUTDOWN', 'SLAVE', 'SONAME', 'SOUNDS', 'SQL', 'SQL_AUTO_IS_NULL', 'SQL_BIG_RESULT',
		'SQL_BIG_SELECTS', 'SQL_BIG_TABLES', 'SQL_BUFFER_RESULT', 'SQL_CACHE', 'SQL_CALC_FOUND_ROWS', 'SQL_LOG_BIN', 'SQL_LOG_OFF',
		'SQL_LOG_UPDATE', 'SQL_LOW_PRIORITY_UPDATES', 'SQL_MAX_JOIN_SIZE', 'SQL_NO_CACHE', 'SQL_QUOTE_SHOW_CREATE', 'SQL_SAFE_UPDATES',
		'SQL_SELECT_LIMIT', 'SQL_SLAVE_SKIP_COUNTER', 'SQL_SMALL_RESULT', 'SQL_WARNINGS', 'START', 'STARTING', 'STATUS', 'STOP', 'STORAGE',
		'STRAIGHT_JOIN', 'STRING', 'STRIPED', 'SUPER', 'TABLE', 'TABLES', 'TEMPORARY', 'TERMINATED', 'THEN', 'TO', 'TRAILING', 'TRANSACTIONAL',    
		'TRUNCATE', 'TYPE', 'TYPES', 'UNCOMMITTED', 'UNION', 'UNIQUE', 'UNLOCK', 'UPDATE', 'USAGE', 'USE', 'USING', 'VALUES', 'VARIABLES',
		'VIEW', 'WHEN', 'WHERE', 'WITH', 'WORK', 'WRITE', 'XOR', 'YEAR_MONTH'
		);

		$sql_skip_reserved_words = array('AS', 'ON', 'USING');
		$sql_special_reserved_words = array('(', ')');

		$sql_raw = str_replace("\n", " ", $sql_raw);

		$sql_formatted = "";

		$prev_word = "";
		$word = "";

		for( $i=0, $j = strlen($sql_raw); $i < $j; $i++ ) {
			$word .= $sql_raw[$i];

			$word_trimmed = trim($word);

			if($sql_raw[$i] == " " || in_array($sql_raw[$i], $sql_special_reserved_words))
			{
				$word_trimmed = trim($word);

				$trimmed_special = false;

				if( in_array($sql_raw[$i], $sql_special_reserved_words) )
				{
					$word_trimmed = substr($word_trimmed, 0, -1);
					$trimmed_special = true;
				}

				$word_trimmed = strtoupper($word_trimmed);

				if( in_array($word_trimmed, $sql_reserved_all) && !in_array($word_trimmed, $sql_skip_reserved_words) )
				{
					if(in_array($prev_word, $sql_reserved_all))
					{
					$sql_formatted .= '<b style="color:darkblue">'.strtoupper(trim($word)).'</b>'.'&nbsp;';
					}
					else
					{
					$sql_formatted .= '<br/>&nbsp;';
					$sql_formatted .= '<b style="color:darkblue">'.strtoupper(trim($word)).'</b>'.'&nbsp;';
					}

					$prev_word = $word_trimmed;
					$word = "";
				}
				else
				{
					$sql_formatted .= trim($word).'&nbsp;';

					$prev_word = $word_trimmed;
					$word = "";
				}
			}
		}

		$sql_formatted .= trim($word);

		return trim($sql_formatted);
	}


	/* Correlation related functions */
	function Correlation($arr1, $arr2)
	{        
		$correlation = 0;
		
		$k = SumProductMeanDeviation($arr1, $arr2);
		$ssmd1 = SumSquareMeanDeviation($arr1);
		$ssmd2 = SumSquareMeanDeviation($arr2);
		
		$product = $ssmd1 * $ssmd2;
		
		$res = sqrt($product);
		
		$correlation = $k / $res;
		
		return $correlation;
	}

	function SumProductMeanDeviation($arr1, $arr2)
	{
		$sum = 0;
		
		$num = count($arr1);
		
		for($i=0; $i<$num; $i++)
		{
			$sum = $sum + ProductMeanDeviation($arr1, $arr2, $i);
		}
		
		return $sum;
	}

	function ProductMeanDeviation($arr1, $arr2, $item)
	{
		return (MeanDeviation($arr1, $item) * MeanDeviation($arr2, $item));
	}

	function SumSquareMeanDeviation($arr)
	{
		$sum = 0;
		
		$num = count($arr);
		
		for($i=0; $i<$num; $i++)
		{
			$sum = $sum + SquareMeanDeviation($arr, $i);
		}
		
		return $sum;
	}

	function SquareMeanDeviation($arr, $item)
	{
		return MeanDeviation($arr, $item) * MeanDeviation($arr, $item);
	}

	function SumMeanDeviation($arr)
	{
		$sum = 0;
		
		$num = count($arr);
		
		for($i=0; $i<$num; $i++)
		{
			$sum = $sum + MeanDeviation($arr, $i);
		}
		
		return $sum;
	}

	function MeanDeviation($arr, $item)
	{
		$average = array_sum($arr)/count($arr);
		
		return $arr[$item] - $average;
	}    

	/* -------------------------------------------- */
	/* ------- GenerateColorGradient -------------- */
	/* -------------------------------------------- */
	function GenerateColorGradient() {
		/* generate a color gradient in an array (green to yellow) */
		$startR = 0xFF; $startG = 0xFF; $startB = 0x66;
		$endR = 0x66; $endG = 0xFF; $endB = 0x66;
		$total = 50;

		for ($i=0; $i<=$total; $i++) {
			$percentSR = ($i/$total)*$startR;
			$percentER = (1-($i/$total))*$endR;
			$colorR = $percentSR + $percentER;

			$percentSG = ($i/$total)*$startG;
			$percentEG = (1-($i/$total))*$endG;
			$colorG = $percentSG + $percentEG;

			$percentSB = ($i/$total)*$startB;
			$percentEB = (1-($i/$total))*$endB;
			$colorB = $percentSB + $percentEB;

			$color = sprintf("%02X%02X%02X", $colorR, $colorG, $colorB);
			$colors[] = $color;
		}

		/* generate gradient from yellow to red */
		$startR = 0xFF; $startG = 0x66; $startB = 0x66;
		$endR = 0xFF; $endG = 0xFF; $endB = 0x66;

		for ($i=0; $i<=$total; $i++) {
			$percentSR = ($i/$total)*$startR;
			$percentER = (1-($i/$total))*$endR;
			$colorR = $percentSR + $percentER;

			$percentSG = ($i/$total)*$startG;
			$percentEG = (1-($i/$total))*$endG;
			$colorG = $percentSG + $percentEG;

			$percentSB = ($i/$total)*$startB;
			$percentEB = (1-($i/$total))*$endB;
			$colorB = $percentSB + $percentEB;

			$color = sprintf("%02X%02X%02X", $colorR, $colorG, $colorB);
			$colors[$i+50] = $color;
		}
		return $colors;
	}


	/* -------------------------------------------- */
	/* ------- GenerateColorGradient2 ------------- */
	/* -------------------------------------------- */
	function GenerateColorGradient2() {
		/* generate a color gradient in an array (green --> blue) */
		$startR = 0x33; $startG = 0xFF; $startB = 0x33;
		$endR = 0x33; $endG = 0x33; $endB = 0xFF;
		$total = 33;

		for ($i=0; $i<=$total; $i++) {
			$percentSR = ($i/$total)*$startR;
			$percentER = (1-($i/$total))*$endR;
			$colorR = $percentSR + $percentER;

			$percentSG = ($i/$total)*$startG;
			$percentEG = (1-($i/$total))*$endG;
			$colorG = $percentSG + $percentEG;

			$percentSB = ($i/$total)*$startB;
			$percentEB = (1-($i/$total))*$endB;
			$colorB = $percentSB + $percentEB;

			$color = sprintf("%02X%02X%02X", $colorR, $colorG, $colorB);
			$colors[] = $color;
		}
		
		/* generate a color gradient in an array (yellow --> green) */
		$startR = 0xFF; $startG = 0xFF; $startB = 0x33;
		$endR = 0x33; $endG = 0xFF; $endB = 0x33;
		$total = 66;

		for ($i=0; $i<=$total; $i++) {
			$percentSR = ($i/$total)*$startR;
			$percentER = (1-($i/$total))*$endR;
			$colorR = $percentSR + $percentER;

			$percentSG = ($i/$total)*$startG;
			$percentEG = (1-($i/$total))*$endG;
			$colorG = $percentSG + $percentEG;

			$percentSB = ($i/$total)*$startB;
			$percentEB = (1-($i/$total))*$endB;
			$colorB = $percentSB + $percentEB;

			$color = sprintf("%02X%02X%02X", $colorR, $colorG, $colorB);
			$colors[] = $color;
		}

		/* generate gradient (red --> yellow) */
		$startR = 0xFF; $startG = 0x33; $startB = 0x33;
		$endR = 0xFF; $endG = 0xFF; $endB = 0x33;

		for ($i=0; $i<=$total; $i++) {
			$percentSR = ($i/$total)*$startR;
			$percentER = (1-($i/$total))*$endR;
			$colorR = $percentSR + $percentER;

			$percentSG = ($i/$total)*$startG;
			$percentEG = (1-($i/$total))*$endG;
			$colorG = $percentSG + $percentEG;

			$percentSB = ($i/$total)*$startB;
			$percentEB = (1-($i/$total))*$endB;
			$colorB = $percentSB + $percentEB;

			$color = sprintf("%02X%02X%02X", $colorR, $colorG, $colorB);
			$colors[$i+66] = $color;
		}
		return $colors;
	}

	
	/* -------------------------------------------- */
	/* ------- GetTags ---------------------------- */
	/* -------------------------------------------- */
	function GetTags($idtype, $id, $modality='') {
		
		$tags = array();

		$col = TagIDColumn($idtype);
		if ($col == "")
			return $tags;

		/* ids are bound as strings, matching the quoted literals this used to build */
		$sqlstring = "select tag from tags where $col = ?";
		$params = array((string)$id);
		if ($idtype == 'series') {
			$sqlstring .= " and modality = ?";
			$params[] = (string)$modality;
		}
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, str_repeat('s', count($params)), ...$params);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$tags[] = $row['tag'];
		}
		mysqli_stmt_close($stmt);
		
		return array_unique($tags);
	}


	/* -------------------------------------------- */
	/* ------- SetTags ---------------------------- */
	/* -------------------------------------------- */
	function SetTags($idtype, $id, $tags, $modality='') {

		/* accept an array, a comma-separated string, or null; normalize to an array so
		   count()/array_map()/foreach() are safe (PHP 8 throws a TypeError on a non-array) */
		if (!is_array($tags))
			$tags = explode(",", (string)$tags);

		/* trim, de-duplicate, and drop NULL/FALSE/empty tags */
		$tags = array_map("trim", $tags);
		$tags = array_unique($tags, SORT_STRING);
		$tags = array_filter($tags, 'strlen');
		
		$col = TagIDColumn($idtype);
		if ($col == "")
			return;
		$id = (string)$id;
		$modality = (string)$modality;

		/* start a transaction */
		$sqlstring = "start transaction";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		
		/* delete any old tags */
		if ($idtype == 'series') {
			$sqlstring = "delete from tags where series_id = ? and modality = ?";
			$params = array($id, $modality);
		}
		else {
			$sqlstring = "delete from tags where $col = ?";
			$params = array($id);
		}
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, str_repeat('s', count($params)), ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);

		/* insert the new tags (ids bound as strings, matching the quoted literals this used to build) */
		if ($idtype == 'series')
			$sqlstring = "insert ignore into tags (series_id, modality, tag) values (?, ?, ?)";
		else
			$sqlstring = "insert ignore into tags ($col, tag) values (?, ?)";
		foreach ($tags as $tag) {
			$params = ($idtype == 'series') ? array($id, $modality, (string)$tag) : array($id, (string)$tag);
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, str_repeat('s', count($params)), ...$params);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
			mysqli_stmt_close($stmt);
		}
		
		/* commit the transaction */
		$sqlstring = "commit";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
	}

	
	/* -------------------------------------------- */
	/* ------- TagIDColumn ------------------------ */
	/* -------------------------------------------- */
	/* maps a GetTags()/SetTags() idtype to its column in the tags table; "" for an unknown idtype */
	function TagIDColumn($idtype) {
		$cols = array('series' => 'series_id', 'study' => 'study_id', 'enrollment' => 'enrollment_id', 'subject' => 'subject_id', 'analysis' => 'analysis_id', 'pipeline' => 'pipeline_id');
		return $cols[$idtype] ?? "";
	}


	/* -------------------------------------------- */
	/* ------- DisplayTags ------------------------ */
	/* -------------------------------------------- */
	function DisplayTags($tags, $idtype) {
		$html = "";
		if (!is_array($tags))
			return $html;

		/* tags are free text: urlencode for the link, escape for the label and title */
		$url = "tags.php?action=displaytag&idtype=" . urlencode((string)$idtype) . "&tag=";
		foreach ($tags as $tag) {
			$tag = (string)$tag;
			$label = htmlspecialchars($tag, ENT_QUOTES);
			$title = htmlspecialchars("Show all {$idtype}s with the '$tag' tag", ENT_QUOTES);
			$html .= "<a href='" . htmlspecialchars($url . urlencode($tag), ENT_QUOTES) . "' class='ui small basic yellow label' title='$title'>$label</a>";
		}
		return $html;
	}

	
	/* -------------------------------------------- */
	/* ------- GetAnalysisPath -------------------- */
	/* -------------------------------------------- */
	function GetAnalysisPath($analysisid) {
		
		/* check for valid analysis ID */
		if (!ValidID($analysisid,'Analysis ID')) { return; }
		
		$sqlstring = "select d.uid, b.study_num, e.pipeline_name, e.pipeline_level from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id left join pipelines e on a.pipeline_id = e.pipeline_id where a.analysis_id = ?";
		$analysisid = (int)$analysisid;
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $analysisid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($analysisid));
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$uid = $row['uid'];
		$studynum = $row['study_num'];
		$pipelinename = $row['pipeline_name'];
		$pipelinelevel = $row['pipeline_level'];

		if ($pipelinelevel == 1) {
			$datapath = $GLOBALS['cfg']['analysisdir'] . "/$uid/$studynum/$pipelinename";
		}
		elseif ($pipelinelevel == 2) {
			$datapath = $GLOBALS['cfg']['groupanalysisdir'] . "/$pipelinename";
		}
		
		return $datapath;
	}

	
	/* -------------------------------------------- */
	/* ------- between ---------------------------- */
	/* -------------------------------------------- */
	/* returns true if val is between min and max   */
	/* returns unknown (-1) if val, min, or max     */
	/* are blank                                    */
	function between($val, $min, $max) {
		//echo "between($min - $val - $max)<br>";
		
		if ($val == "") return -1;
		if ($min == "") return -1;
		if ($max == "") return -1;
		
		if (($val >= $min) && ($val <= $max))
			return 1;
		else
			return 0;
	}
	
	
	/* -------------------------------------------- */
	/* ------- median ----------------------------- */
	/* -------------------------------------------- */
	function median()
	{
		$args = func_get_args();

		switch(func_num_args())
		{
			case 0:
				trigger_error('median() requires at least one parameter',E_USER_WARNING);
				return false;
				break;

			case 1:
				$args = array_pop($args);
				// fallthrough

			default:
				if(!is_array($args)) {
					trigger_error('median() requires a list of numbers to operate on or an array of numbers',E_USER_NOTICE);
					return false;
				}

				sort($args);
				
				$n = count($args);
				$h = intval($n / 2);

				if($n % 2 == 0) { 
					$median = ($args[$h] + $args[$h-1]) / 2; 
				} else { 
					$median = $args[$h]; 
				}

				break;
		}
		
		return $median;
	}

	
	/* -------------------------------------------- */
	/* ------- mean ------------------------------- */
	/* -------------------------------------------- */
	function mean($arr)
	{
	   if (!is_array($arr)) return false;

	   return array_sum($arr)/count($arr);
	}
	
	
	/* -------------------------------------------- */
	/* ------- PrintBeta -------------------------- */
	/* -------------------------------------------- */
	function PrintBeta() {
		?>
		<span style="color: gray; font-size:8pt; padding: 0px 3px; font-weight: normal;">BETA</span>
		<?
	}

	
	/* -------------------------------------------- */
	/* ------- find_all_files --------------------- */
	/* -------------------------------------------- */
	function find_all_files($dir)
	{
		$result = [];
		$root = scandir($dir);
		foreach($root as $value) 
		{ 
			if($value === '.' || $value === '..') {continue;} 
			if(is_file("$dir/$value")) { $result[]="$dir/$value"; continue; }
			if (is_array(find_all_files("$dir/$value"))) {
				foreach(find_all_files("$dir/$value") as $value)
				{
					$result[]=$value; 
				}
			}
		} 
		return $result; 
	}

	
	// Function to calculate square of value - mean
	function sd_square($x, $mean) { return pow($x - $mean,2); }

	
	// Function to calculate standard deviation (uses sd_square)    
	function sd($array) {
		// square root of sum of squares devided by N-1
		/* sample SD is undefined for fewer than 2 values; guard against PHP 8 DivisionByZeroError / count(null) */
		if (!is_array($array) || count($array) < 2) { return 0; }
		return sqrt(array_sum(array_map("sd_square", $array, array_fill(0,count($array), (array_sum($array) / count($array)) ) ) ) / (count($array)-1) );
	}
	
	
	function natksort($array) {
		// Like ksort but uses natural sort instead
		$keys = array_keys($array);
		natsort($keys);
		foreach ($keys as $k)
			$new_array[$k] = $array[$k];
		
		return $new_array;
	}	

	/* -------------------------------------------- */
	/* ------- check_for_fatal -------------------- */
	/* -------------------------------------------- */
	/* Shutdown handler for fatal errors (including PHP 8's uncaught TypeError/ValueError). PHP has
	   already written the error to its error log (log_errors), so this only tells the user something
	   went wrong. The message, file and line are shown only when display_errors is on (dev); production
	   shows a generic message so paths and code details aren't disclosed. Warnings, notices and
	   deprecations use PHP's normal handling: logged, and displayed only when display_errors is on */
	function check_for_fatal() {
		$error = error_get_last();
		if (($error === null) || !in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true))
			return;

		$display = filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN) || (ini_get('display_errors') === 'stderr');
		?>
		<div class="ui text container" style="margin-top: 15px">
			<div class="ui negative message">
				<div class="header">An internal error occurred</div>
				<p>The details have been written to the server's error log.</p>
				<? if ($display) { ?>
				<p><tt><?=htmlspecialchars($error['message'] ?? '')?></tt><br>
				<?=htmlspecialchars($error['file'] ?? '')?> line <?=(int)($error['line'] ?? 0)?></p>
				<? } ?>
			</div>
		</div>
		<?
	}

	register_shutdown_function("check_for_fatal");
	
	
	/* -------------------------------------------- */
	/* ------- ArrayToTextTable ------------------- */
	/* -------------------------------------------- */
	/**
	 * Array to Text Table Generation Class
	 *
	 * @author Tony Landis <tony@tonylandis.com>
	 * @link http://www.tonylandis.com/
	 * @copyright Copyright (C) 2006-2009 Tony Landis
	 * @license http://www.opensource.org/licenses/bsd-license.php
	 */
	class ArrayToTextTable
	{
		/** 
		 * @var array The array for processing
		 */
		private $rows;

		/** 
		 * @var int The column width settings
		 */
		private $cs = array();

		/**
		 * @var int The Row lines settings
		 */
		private $rs = array();

		/**
		 * @var int The Column index of keys
		 */
		private $keys = array();

		/**
		 * @var int Max Column Height (returns)
		 */
		private $mH = 1;

		/**
		 * @var int Max Row Width (chars)
		 */
		private $mW = 60;

		private $head  = false;
		private $pcen  = "+";
		private $prow  = "-";
		private $pcol  = "|";
		
		
		/** Prepare array into textual format
		 *
		 * @param array $rows The input array
		 * @param bool $head Show heading
		 * @param int $maxWidth Max Column Height (returns)
		 * @param int $maxHeight Max Row Width (chars)
		 */
		public function ArrayToTextTable($rows)
		{
			$this->rows =& $rows;
			$this->cs=array();
			$this->rs=array();
	 
			if(!$xc = count($this->rows)) return false; 
			$this->keys = array_keys($this->rows[0]);
			$columns = count($this->keys);
			
			for($x=0; $x<$xc; $x++)
				for($y=0; $y<$columns; $y++)    
					$this->setMax($x, $y, $this->rows[$x][$this->keys[$y]]);
		}
		
		/**
		 * Show the headers using the key values of the array for the titles
		 * 
		 * @param bool $bool
		 */
		public function showHeaders($bool)
		{
		   if($bool) $this->setHeading(); 
		} 
		
		/**
		 * Set the maximum width (number of characters) per column before truncating
		 * 
		 * @param int $maxWidth
		 */
		public function setMaxWidth($maxWidth)
		{
			$this->mW = (int) $maxWidth;
		}
		
		/**
		 * Set the maximum height (number of lines) per row before truncating
		 * 
		 * @param int $maxHeight
		 */
		public function setMaxHeight($maxHeight)
		{
			$this->mH = (int) $maxHeight;
		}
		
		/**
		 * Prints the data to a text table
		 *
		 * @param bool $return Set to 'true' to return text rather than printing
		 * @return mixed
		 */
		public function render($return=false)
		{
			#if($return) ob_start(null, 0, true); 
	  
			$s = "";
			
			$s .= $this->printLine();
			$s .= $this->printHeading();
			
			$rc = count($this->rows);
			for($i=0; $i<$rc; $i++) $s .= $this->printRow($i);
			
			$s .= $this->printLine(false);

			return $s;
			
			#if($return) {
			#	$contents = ob_get_contents();
			#	ob_end_clean();
			#	return $contents;
			#}
		}

		private function setHeading()
		{
			$data = array();  
			foreach($this->keys as $colKey => $value)
			{ 
				$this->setMax(false, $colKey, $value);
				$data[$colKey] = strtoupper($value);
			}
			if(!is_array($data)) return false;
			$this->head = $data;
		}

		private function printLine($nl=true)
		{
			$s = "";
			
			$s .= $this->pcen;
			foreach($this->cs as $key => $val)
				$s .= $this->prow .
					str_pad('', $val, $this->prow, STR_PAD_RIGHT) .
					$this->prow .
					$this->pcen;
			if($nl) $s .= "\n";
			return $s;
		}

		private function printHeading()
		{
			$s = "";
			
			if(!is_array($this->head)) return false;

			$s = $this->pcol;
			foreach($this->cs as $key => $val)
				$s .= ' '.
					str_pad($this->head[$key], $val, ' ', STR_PAD_BOTH) .
					' ' .
					$this->pcol;

			$s .= "\n";
			$s .= $this->printLine();
		}

		private function printRow($rowKey)
		{
			$s = "";
			
			// loop through each line
			for($line=1; $line <= $this->rs[$rowKey]; $line++)
			{
				$s .= $this->pcol;  
				for($colKey=0; $colKey < count($this->keys); $colKey++)
				{ 
					$s .= " ";
					$s .= str_pad(substr($this->rows[$rowKey][$this->keys[$colKey]], ($this->mW * ($line-1)), $this->mW), $this->cs[$colKey], ' ', STR_PAD_RIGHT);
					$s .= " " . $this->pcol;          
				}  
				$s .= "\n";
			}
			return $s;
		}

		private function setMax($rowKey, $colKey, &$colVal)
		{ 
			$w = strlen($colVal);
			$h = 1;
			if($w > $this->mW)
			{
				$h = ceil($w % $this->mW);
				if($h > $this->mH) $h=$this->mH;
				$w = $this->mW;
			}
	 
			if(!isset($this->cs[$colKey]) || $this->cs[$colKey] < $w)
				$this->cs[$colKey] = $w;

			if($rowKey !== false && (!isset($this->rs[$rowKey]) || $this->rs[$rowKey] < $h))
				$this->rs[$rowKey] = $h;
		}
	}
	
	
	/* -------------------------------------------- */
	/* ------- diff ------------------------------- */
	/* -------------------------------------------- */
	function diff($old, $new){
		$matrix = array();
		$maxlen = 0;
		foreach($old as $oindex => $ovalue){
			$nkeys = array_keys($new, $ovalue);
			foreach($nkeys as $nindex){
				$matrix[$oindex][$nindex] = isset($matrix[$oindex - 1][$nindex - 1]) ?
					$matrix[$oindex - 1][$nindex - 1] + 1 : 1;
				if($matrix[$oindex][$nindex] > $maxlen){
					$maxlen = $matrix[$oindex][$nindex];
					$omax = $oindex + 1 - $maxlen;
					$nmax = $nindex + 1 - $maxlen;
				}
			}   
		}
		if($maxlen == 0) return array(array('d'=>$old, 'i'=>$new));
		return array_merge(
			diff(array_slice($old, 0, $omax), array_slice($new, 0, $nmax)),
			array_slice($new, $nmax, $maxlen),
			diff(array_slice($old, $omax + $maxlen), array_slice($new, $nmax + $maxlen)));
	}

	
	/* -------------------------------------------- */
	/* ------- GetStyledDiff ---------------------- */
	/* -------------------------------------------- */
	function GetStyledDiff($old, $new) {
		$ret = '';
		$diff = diff(preg_split("/[\s]+/", $old), preg_split("/[\s]+/", $new));
		foreach($diff as $k){
			if(is_array($k))
				$ret .= (!empty($k['d'])?"<del>".implode(' ',$k['d'])."</del> ":'').
					(!empty($k['i'])?"<ins>".implode(' ',$k['i'])."</ins> ":'');
			else $ret .= $k . ' ';
		}
		return $ret;
	}
	
	
	/* -------------------------------------------- */
	/* ------- GetSubjectRowIDByProject ----------- */
	/* -------------------------------------------- */
	/* returns [subject_id, uid] of the active subject enrolled in $projectid whose UID or one of whose
	   alternate IDs is $id, or [null, null]. Bound ($id comes from uploaded CSVs). Starts from subjects,
	   so a subject with no alternate IDs is still found by UID */
	function GetSubjectRowIDByProject($id, $projectid) {
		$id = (string)$id;
		$projectid = (int)$projectid;
		$sqlstring = "select b.subject_id, b.uid from subjects b join enrollment c on b.subject_id = c.subject_id left join subject_altuid a on a.subject_id = b.subject_id where c.project_id = ? and (b.uid = ? or a.altuid = ?) and b.isactive = 1 limit 1";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iss', $projectid, $id, $id);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$projectid, $id, $id]);
		$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		
		return array($row['subject_id'] ?? null, $row['uid'] ?? null);
	}
	

	/* -------------------------------------------- */
	/* ------- array_msort ------------------------ */
	/* -------------------------------------------- */
	function array_msort($array, $cols)
	{
		$colarr = array();
		foreach ($cols as $col => $order) {
			$colarr[$col] = array();
			foreach ($array as $k => $row) { $colarr[$col]['_'.$k] = strtolower($row[$col]); }
		}
		/* array_multisort(col1, order1, col2, order2, ...): build the argument list directly (the column
		   arrays by reference) rather than eval()ing a string built from $cols */
		$args = array();
		foreach ($cols as $col => $order) {
			$args[] = &$colarr[$col];
			$args[] = (int)$order;
		}
		if (count($args) > 0)
			call_user_func_array('array_multisort', $args);
		$ret = array();
		foreach ($colarr as $col => $arr) {
			foreach ($arr as $k => $v) {
				$k = substr($k,1);
				if (!isset($ret[$k])) $ret[$k] = $array[$k];
				$ret[$k][$col] = $array[$k][$col];
			}
		}
		return $ret;

	}


	/* -------------------------------------------- */
	/* ------- startsWith ------------------------- */
	/* -------------------------------------------- */
	function startsWith($haystack, $needle) {
		$length = strlen($needle);
		return (substr($haystack, 0, $length) === $needle);
	}


	/* -------------------------------------------- */
	/* ------- endsWith --------------------------- */
	/* -------------------------------------------- */
	function endsWith($haystack, $needle) {
		$length = strlen($needle);
		if ($length == 0)
			return true;

		return (substr($haystack, -$length) === $needle);
	}

	/* -------------------------------------------- */
	/* ------- contains --------------------------- */
	/* -------------------------------------------- */
	function contains($haystack, $needle) {
		if (strpos($haystack, $needle) !== false)
			return true;
		else
			return false;
	}
	
	
	/* -------------------------------------------- */
	/* ------- StartHTMLTable --------------------- */
	/* -------------------------------------------- */
	function StartHTMLTable($cols, $class, $id) {
		?>
		<table class="<?=$class?>" id="<?=$id?>">
			<thead>
				<tr>
				<?
				foreach ($cols as $col) {
					?>
					<th><?=$col?></th>
					<?
				}
				?>
				</tr>
			</thead>
			<tbody>
		<?
	}
	
	
	/* -------------------------------------------- */
	/* ------- EndHTMLTable ----------------------- */
	/* -------------------------------------------- */
	function EndHTMLTable() {
		?>
			</tbody>
		</table>
		<?
	}


	/* -------------------------------------------- */
	/* ------- RunSystemChecks -------------------- */
	/* -------------------------------------------- */
	function RunSystemChecks() {
		$errors = array();
		$warnings = array();
		
		/* check if the nidb executable has execute permissions */
		$nidbexe = $GLOBALS['cfg']['nidbdir'] . "/bin/nidb";
		if (!is_executable($nidbexe))
			array_push($errors, "<tt>$nidbexe</tt> executable does not have execute permissions");
		
		/* check if any disks are full */
		
		/* check if load is above 100% */
		
		/* check if import, export, or fileio modules are disabled */
		$sqlstring = "select * from modules where module_name = 'import' and module_isactive = 0";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		if (mysqli_num_rows($result) > 0)
			array_push($warnings, "<tt>import</tt> module is disabled. New images will not archived");
		
		$sqlstring = "select * from modules where module_name = 'export' and module_isactive = 0";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		if (mysqli_num_rows($result) > 0)
			array_push($warnings, "<tt>export</tt> module is disabled. Requested exports will not be processed");
		
		$sqlstring = "select * from modules where module_name = 'fileio' and module_isactive = 0";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		if (mysqli_num_rows($result) > 0)
			array_push($warnings, "<tt>fileio</tt> module is disabled. Any back-end changes will not be performed");
		
		
		if (count($errors) > 0) {
			echo "<br>";
			Error("System Error. Contact NiDB administrator<br> <ul><li>" . implode2("<li>", $errors) . "</ul>");
		}
		if (count($warnings) > 0) {
			echo "<br>";
			Notice("Warning. Contact NiDB administrator<br> <ul><li>" . implode2("<li>", $warnings) . "</ul>");
		}
		else
			return false;
	}
	
	
	/* -------------------------------------------- */
	/* ------- GetNiDBVersion --------------------- */
	/* -------------------------------------------- */
	function GetNiDBVersion() {
		
		/* check if the nidb executable script exists */
		$nidbsh = $GLOBALS['cfg']['nidbdir'] . "/bin/./nidb -v";
		$nidbver = shell_exec($nidbsh);
		$nidbver = trim(str_replace("Neuroinformatics Database (NiDB) ", "", $nidbver));
		
		//echo "Running [$nidbsh] returned [$nidbver]<br>";
		return $nidbver;
	}

	/* -------------------------------------------- */
	/* ------- isEmpty ---------------------------- */
	/* -------------------------------------------- */
	function isEmpty($s) {
		if (trim($s) == "")
			return true;
		else
			return false;
	}
	
	
	/* -------------------------------------------- */
	/* ------- StartSQLTransaction ---------------- */
	/* -------------------------------------------- */
	function StartSQLTransaction() {
		/* start a transaction */
		$sqlstring = "start transaction";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
	}


	/* -------------------------------------------- */
	/* ------- CommitSQLTransaction --------------- */
	/* -------------------------------------------- */
	function CommitSQLTransaction() {
		/* commit transaction */
		$sqlstring = "commit";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
	}


	/* -------------------------------------------- */
	/* ------- DuplicateSQLRow -------------------- */
	/* -------------------------------------------- */
	/* newvals is an associative array with fields to be changed, and their new values */
	function DuplicateSQLRow($table, $pk, $id, $newvals) {
		/* setup: $newvals['column'] = newval */

		/* table and column names can't be bound, so they must be plain identifiers */
		$ident = '/^[A-Za-z0-9_]+$/';
		if (!preg_match($ident, $table) || !preg_match($ident, $pk)) {
			Error("DuplicateSQLRow: invalid table or key name");
			return 0;
		}
		foreach ($newvals as $col => $val) {
			if (!preg_match($ident, $col)) {
				Error("DuplicateSQLRow: invalid column name");
				return 0;
			}
		}
		
		$tmptable = GenerateRandomString(10);
		StartSQLTransaction();

		$id = (int)$id;
		$sqlstring = "create temporary table `$tmptable` select * from `$table` where `$pk` = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $id);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($id));
		mysqli_stmt_close($stmt);
		
		$sqlstring = "update `$tmptable` set `$pk` = NULL";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		
		foreach ($newvals as $col => $val) {
			$sqlstring = "update `$tmptable` set `$col` = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			$type = is_int($val) ? 'i' : 's';
			mysqli_stmt_bind_param($stmt, $type, $val);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($val));
			mysqli_stmt_close($stmt);
		}
		
		$sqlstring = "insert ignore into `$table` select * from `$tmptable`";
		//PrintSQL($sqlstring);
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		$rowid = mysqli_insert_id($GLOBALS['linki']);
		
		$sqlstring = "drop temporary table if exists `$tmptable`";
		//PrintSQL($sqlstring);
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);

		CommitSQLTransaction();
		
		return $rowid;
	}


	/* -------------------------------------------- */
	/* ------- ParseCSV --------------------------- */
	/* -------------------------------------------- */
	function ParseCSV($s) {
		
		$lines = explode( "\n", $s );
		$headers = str_getcsv( array_shift( $lines ) );
		$data = array();
		foreach ( $lines as $line ) {
			$row = array();
			foreach ( str_getcsv( $line ) as $key => $field )
				$row[ trim($headers[ trim($key) ]) ] = $field;
			
			$row = array_filter( $row );
			$data[] = $row;
		}
		//PrintVariable($data);

		return $data;
	}
	
	
	/* -------------------------------------------- */
	/* ------- ShellWords ------------------------- */
	/* -------------------------------------------- */
	function ShellWords($line) {
        $line .= ' ';

		//PrintVariable($line);
		
        $pattern = '/\G\s*(?>([^\s\\\'\"]+)|\'([^\']*)\'|"((?:[^\"\\\\]|\\.)*)"|(\\.?)|(\S))(\s|\z)?/m';
        preg_match_all($pattern, $line, $matches, PREG_SET_ORDER);
		//PrintVariable($matches);

        $words = array();
        $field = '';

        foreach ($matches as $set) {
            # Index #0 is the full match.
            array_shift($set);

			//echo "$word, $sq, $dq, $esc, $garbage, $sep<br>";
            @list($word, $sq, $dq, $esc, $garbage, $sep) = $set;

            if ($garbage) {
				//echo "[$garbage]<br>";
                throw new \UnexpectedValueException("Unmatched double quote: '$line'");
            }

			if (trim($dq) != "")
				$field = $dq;
			elseif (trim($sq) != "")
				$field = $sq;
			elseif (trim($word) != "")
				$field = $word;
            //$field .= ($dq ?: $sq ?: $word);
			//echo "[$field]<br>";
            //if (strlen($sep) > 0) {
				if (trim($field) > "") {
					$words[] = $field;
					$field = '';
				}
            //}
        }

        return $words;
    }


	/* -------------------------------------------- */
	/* ------- GetSQLComparison ------------------- */
	/* -------------------------------------------- */
	function GetSQLComparison($c) {
		$comp = "";
		$num = 0;
		
		$c = preg_replace('/\s/', '', $c);

		if (substr($c,0,2) == '>=') {
			$comp = ">=";
			$num = substr($c,2);
		}
		elseif (substr($c,0,2) == '<=') {
			$comp = "<=";
			$num = substr($c,2);
		}
		elseif (substr($c,0,1) == '>') {
			$comp = ">";
			$num = substr($c,1);
		}
		elseif (substr($c,0,1) == '<') {
			$comp = "<";
			$num = substr($c,1);
		}
		elseif (substr($c,0,1) == '~') {
			$comp = "<>";
			$num = substr($c,1);
		}
		else {
			$comp = "=";
			$num = $c;
		}
		
		return array($comp, $num);
	}


	/* -------------------------------------------- */
	/* ------- CSRFTokenField --------------------- */
	/* -------------------------------------------- */
	/* returns the hidden input that carries the CSRF token. Include this inside any <form> that
	   changes state, and verify it in the receiving page with VerifyCSRFToken() */
	function CSRFTokenField() {
		return '<input type="hidden" name="csrftoken" value="' . htmlspecialchars($_SESSION['csrftoken'] ?? '') . '">';
	}


	/* -------------------------------------------- */
	/* ------- PostActionButton ------------------- */
	/* -------------------------------------------- */
	/* echoes a small inline POST form carrying the CSRF token, whose submit button wraps $inner (HTML,
	   not escaped). Replaces a GET link that triggered a mutating action. $fields are the hidden
	   name => value pairs (escaped here). With no $buttonclass the button is unstyled, so an icon or
	   text inside looks like it did as a link. $confirm, if given, is shown in a confirm() dialog */
	function PostActionButton($page, $fields, $inner, $buttonclass = '', $confirm = '', $title = '') {
		$onsubmit = ($confirm != '') ? ' onsubmit="return confirm(' . htmlspecialchars(json_encode($confirm), ENT_QUOTES) . ')"' : '';
		$style = ($buttonclass == '') ? ' style="background: none; border: none; padding: 0; margin: 0; cursor: pointer; font: inherit; color: inherit"' : '';
		$titleattr = ($title != '') ? ' title="' . htmlspecialchars($title, ENT_QUOTES) . '"' : '';
		echo '<form method="post" action="' . htmlspecialchars($page, ENT_QUOTES) . '" style="display: inline"' . $onsubmit . '>';
		echo CSRFTokenField();
		foreach ($fields as $name => $value)
			echo '<input type="hidden" name="' . htmlspecialchars($name, ENT_QUOTES) . '" value="' . htmlspecialchars((string)$value, ENT_QUOTES) . '">';
		echo '<button type="submit" class="' . htmlspecialchars($buttonclass, ENT_QUOTES) . '"' . $style . $titleattr . '>' . $inner . '</button>';
		echo '</form>';
	}


	/* -------------------------------------------- */
	/* ------- VerifyCSRFToken -------------------- */
	/* -------------------------------------------- */
	/* returns true if the request carries this session's CSRF token. Displays an error and returns
	   false if it does not, so the caller can decline to act. Fails closed: if no token has been
	   minted for this session, nothing verifies. */
	function VerifyCSRFToken($showerror=true) {

		$token = $_POST['csrftoken'] ?? '';

		/* hash_equals is constant-time, and avoids PHP comparing a token to a non-string loosely */
		if ((!empty($_SESSION['csrftoken'])) && (is_string($token)) && (hash_equals($_SESSION['csrftoken'], $token)))
			return true;

		if ($showerror)
			Error("This request could not be verified, and was not performed. Your session may have expired - please reload the page and try again.");

		return false;
	}


	/* -------------------------------------------- */
	/* ------- GetSafeAction ---------------------- */
	/* -------------------------------------------- */
	/* returns the request's "action". If the action is in $mutatingactions, it is only returned when
	   the request is a POST carrying this session's CSRF token; otherwise an error is displayed and ""
	   is returned, so the page falls through to its default (read-only) view. This blocks mutating
	   actions triggered by a link, an <img> tag, a prefetcher, or a form on another site. */
	function GetSafeAction($mutatingactions) {
		$action = GetVariable("action");

		if (in_array($action, $mutatingactions, true)) {
			if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
				Error("This action must be submitted from a form, and was not performed. Please return to the page and try again.");
				return "";
			}
			if (!VerifyCSRFToken())
				return "";
		}

		return $action;
	}


	/* -------------------------------------------- */
	/* ------- Error ------------------------------ */
	/* -------------------------------------------- */
	function Error($msg, $close=true) {
		?>
		<div class="ui text container">
			<div class="ui negative message">
				<? if ($close) { ?><i class="close icon"></i> <? } ?>
				<div class="header">Error</div>
				<p><?=$msg?></p>
			</div>
		</div>
		<br>
		<?
	}


	/* -------------------------------------------- */
	/* ------- Warning ---------------------------- */
	/* -------------------------------------------- */
	function Warning($msg) {
		?>
		<div class="ui text container">
			<div class="ui warning message">
				<i class="close icon"></i>
				<div class="header">Warning</div>
				<p><?=$msg?></p>
			</div>
		</div>
		<br>
		<?
	}


	/* -------------------------------------------- */
	/* ------- Notice ----------------------------- */
	/* -------------------------------------------- */
	function Notice($msg, $title="Notice") {
		?>
		<div class="ui text container">
			<div class="ui info message">
				<i class="close icon"></i>
				<div class="header"><?=$title?></div>
				<p><?=$msg?></p>
			</div>
		</div>
		<br>
		<?
	}


	/* -------------------------------------------- */
	/* ------- CanAccessExport -------------------- */
	/* -------------------------------------------- */
	/* true if the export exists and the current user requested it or is a site admin. Project admins
	   are deliberately not included. Package exports (filetype 'package') also need the PACKAGES user
	   permission (admins bypass): without it the user loses access to them (decision 2026-12-16).
	   Used by requeststatus.php and exportdownload.php */
	function CanAccessExport($exportid) {
		$exportid = (int)$exportid;
		if ($exportid < 1) return false;

		$sqlstring = "select username, filetype from exports where export_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, "i", $exportid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$exportid]);
		mysqli_stmt_close($stmt);
		if (!$result || (mysqli_num_rows($result) < 1)) return false;
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);

		$username = (string)($GLOBALS['username'] ?? '');
		if ($username == '') return false;

		if ((($row['filetype'] ?? '') == 'package') && !UserPermissionAllowed('PACKAGES')) return false;

		return (($GLOBALS['issiteadmin'] ?? 0) || ((string)$row['username'] === $username));
	}


	/* -------------------------------------------- */
	/* ------- GetExportDir ----------------------- */
	/* -------------------------------------------- */
	/* the directory moduleExport writes an export's output to, chosen by destination and file type.
	   Old exports are deleted from both, see ExportRetentionDays(). Mirrors the table in moduleExport::ExportLocal(). Returns "" for
	   destinations whose output isn't in either directory (nfs, remotenidb, ...)
	
	     destinationtype   filetype   directory
	     ---------------   --------   -----------
	     web               package    downloaddir
	     web               (other)    exportdir
	     ndar, ndarcsv                downloaddir
	     localftp                     exportdir
	*/
	function GetExportDir($destinationtype, $filetype) {
		switch ((string)$destinationtype) {
			case "web":
				$key = ($filetype == "package") ? "downloaddir" : "exportdir";
				break;
			case "localftp":
				$key = "exportdir";
				break;
			case "ndar":
			case "ndarcsv":
				$key = "downloaddir";
				break;
			default:
				return "";
		}
		return rtrim(trim($GLOBALS['cfg'][$key] ?? ''), "/");
	}


	/* -------------------------------------------- */
	/* ------- ExportRetentionDays ---------------- */
	/* -------------------------------------------- */
	/* how many days an export's files are kept before the nightly maintenance module deletes them.
	   Must match moduleMaintenance::Run(): [exportdir] 30 days, [downloaddir] 90 days */
	function ExportRetentionDays($destinationtype, $filetype) {
		if (($destinationtype == "ndar") || ($destinationtype == "ndarcsv") || (($destinationtype == "web") && ($filetype == "package")))
			return 90;
		return 30;
	}


	/* -------------------------------------------- */
	/* ------- GetExportZipPath ------------------- */
	/* -------------------------------------------- */
	/* path of the web-download .zip for an export, or "" if none exists. The name is built from the
	   integer export id only (never from user input or exports.exported_path). moduleExport writes
	   NIDB-<id>.zip (web, BIDS, NDA web download) or NiDB-Squirrel-<id>.sqrl (squirrel; the squirrel
	   library always gives new packages a .sqrl extension) into the directory given by GetExportDir().
	   NiDB-Squirrel-<id>.zip is still checked for older exports. Both [exportdir] and [downloaddir]
	   must be outside the [webdir] */
	function GetExportZipPath($exportid) {
		$exportid = (int)$exportid;
		if ($exportid < 1) return "";

		$sqlstring = "select destinationtype, filetype from exports where export_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $exportid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$exportid]);
		mysqli_stmt_close($stmt);
		if (!$result || (mysqli_num_rows($result) < 1)) return "";
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);

		$dir = GetExportDir($row['destinationtype'] ?? '', $row['filetype'] ?? '');
		if ($dir == '') return "";

		/* also check the other directory: web exports made before the move to [exportdir] (and any
		   nidb binary built before that change) wrote NIDB-<id>.zip to [downloaddir] */
		$dirs = array($dir);
		foreach (array('exportdir', 'downloaddir') as $key) {
			$d = rtrim(trim($GLOBALS['cfg'][$key] ?? ''), "/");
			if (($d != '') && !in_array($d, $dirs)) $dirs[] = $d;
		}

		foreach ($dirs as $d) {
			foreach (array("NIDB-$exportid.zip", "NiDB-Squirrel-$exportid.sqrl", "NiDB-Squirrel-$exportid.zip") as $f) {
				if (is_file("$d/$f")) return "$d/$f";
			}
		}
		return "";
	}


	/* -------------------------------------------- */
	/* ------- StreamFile ------------------------- */
	/* -------------------------------------------- */
	/* send a file to the browser as an attachment, with HTTP Range support so large downloads can be
	   resumed. Handles a single range ("bytes=a-b", "bytes=a-", "bytes=-n"); multi-range requests get
	   the whole file. If-Range is honoured, so a resume against a file that has since changed gets the
	   whole new file instead of a mix of old and new bytes. The caller must already have checked
	   permissions. Exits when done */
	function StreamFile($path, $downloadname, $contenttype = "application/octet-stream") {
		clearstatcache(true, $path);
		$size = @filesize($path);
		$fp = ($size === false) ? false : @fopen($path, 'rb');
		if ($fp === false) {
			http_response_code(404);
			exit('File not found');
		}

		/* keep going if the client goes away mid-transfer so the cleanup below always runs, and release
		   the session lock so the user's other pages aren't blocked for the length of the download */
		ignore_user_abort(true);
		set_time_limit(0);
		if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
		@ini_set('zlib.output_compression', 'Off');
		while (ob_get_level() > 0) { ob_end_clean(); }

		$mtime = filemtime($path);
		$etag = '"' . dechex($size) . '-' . dechex($mtime) . '"';
		$lastmodified = gmdate('D, d M Y H:i:s', $mtime) . ' GMT';

		$start = 0;
		$end = $size - 1;
		$partial = false;

		$range = $_SERVER['HTTP_RANGE'] ?? '';
		$ifrange = trim($_SERVER['HTTP_IF_RANGE'] ?? '');
		$rangeok = ($ifrange == '') || ($ifrange === $etag) || ($ifrange === $lastmodified);
		if (($range != '') && $rangeok && ($size > 0) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($range), $m)) {
			if (($m[1] === '') && ($m[2] !== '')) {
				/* suffix range: the last n bytes */
				$n = (int)$m[2];
				if ($n > 0) {
					$start = max(0, $size - $n);
					$partial = true;
				}
			}
			elseif ($m[1] !== '') {
				$start = (int)$m[1];
				if ($m[2] !== '') $end = min((int)$m[2], $size - 1);
				$partial = true;
			}

			if ($partial && (($start > $end) || ($start >= $size))) {
				fclose($fp);
				http_response_code(416);
				header("Content-Range: bytes */$size");
				exit;
			}
		}

		/* only filename-safe characters in the suggested name */
		$downloadname = trim(preg_replace('/[^A-Za-z0-9._-]+/', '_', (string)$downloadname), '_.');
		if ($downloadname == '') $downloadname = "download";

		$length = $end - $start + 1;
		if ($partial) {
			http_response_code(206);
			header("Content-Range: bytes $start-$end/$size");
		}
		header("Content-Type: $contenttype");
		header("Content-Disposition: attachment; filename=\"$downloadname\"");
		header("Content-Length: $length");
		header("Accept-Ranges: bytes");
		header("ETag: $etag");
		header("Last-Modified: $lastmodified");
		header("Cache-Control: private, no-store");
		header("X-Content-Type-Options: nosniff");

		if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') {
			fclose($fp);
			exit;
		}

		if ($start > 0) fseek($fp, $start);
		$remaining = $length;
		while (($remaining > 0) && !feof($fp)) {
			$buf = fread($fp, (int)min(1048576, $remaining));
			if (($buf === false) || ($buf === '')) break;
			echo $buf;
			flush();
			$remaining -= strlen($buf);
			if (connection_aborted()) break;
		}
		fclose($fp);
		exit;
	}


	/* -------------------------------------------- */
	/* ------- PublicDatasetAccessSQL ------------- */
	/* -------------------------------------------- */
	/* SQL condition, on the alias d (public_datasets), that is true when the current user may download
	   from the dataset. A dataset with no publicdataset_user rows is open to every logged-in user. A
	   dataset with any rows (even ones for deleted users, or with allow_access = 0) is restricted to
	   users with an unexpired allow_access = 1 row. Admins can access every dataset.
	   Binds two integers, in this order: IsAdminUser() as 0/1, then the user id. See
	   PublicDatasetAccessParams() */
	function PublicDatasetAccessSQL() {
		return "(? = 1"
			. " or not exists (select 1 from publicdataset_user pu where pu.publicdataset_id = d.publicdataset_id)"
			. " or exists (select 1 from publicdataset_user pu where pu.publicdataset_id = d.publicdataset_id and pu.user_id = ? and pu.allow_access = 1 and (pu.access_expiredate is null or pu.access_expiredate > now())))";
	}


	/* -------------------------------------------- */
	/* ------- PublicDatasetAccessParams ---------- */
	/* -------------------------------------------- */
	/* the two values bound to the placeholders in PublicDatasetAccessSQL() ('ii') */
	function PublicDatasetAccessParams() {
		return array(IsAdminUser() ? 1 : 0, (int)($_SESSION['userid'] ?? 0));
	}


	/* -------------------------------------------- */
	/* ------- GetPublicDownloadPath -------------- */
	/* -------------------------------------------- */
	/* path of a public download's file: [downloaddir]/public/<publicdownload_id>/<download_filename>.
	   Built from the integer id and the file name only (any directory part is dropped). Does not check
	   access or whether the file exists. Returns "" if the id, file name or [downloaddir] is unusable */
	function GetPublicDownloadPath($publicdownloadid, $filename) {
		$dir = GetPublicDownloadDir($publicdownloadid);
		$filename = basename((string)$filename);
		if (($dir == "") || ($filename == "") || ($filename == ".") || ($filename == ".."))
			return "";
		return "$dir/$filename";
	}


	/* -------------------------------------------- */
	/* ------- CanCreatePublicDownloads ----------- */
	/* -------------------------------------------- */
	/* true if the current user may export data into a public dataset (Search, Packages): admins and
	   site admins, when public downloads are turned on */
	function CanCreatePublicDownloads() {
		return (IsAdminUser() && !empty($GLOBALS['cfg']['enablepublicdownloads']));
	}


	/* -------------------------------------------- */
	/* ------- PublicDownloadExportFields --------- */
	/* -------------------------------------------- */
	/* echoes the form fields for exporting into a public dataset: publicdatasetid, publicdownloadname,
	   publicdownloaddesc. Read by CreatePublicDownloadForExport() */
	function PublicDownloadExportFields() {
		$result = MySQLiQuery("select publicdataset_id, dataset_name from public_datasets order by dataset_name", __FILE__, __LINE__);
		$datasets = array();
		while ($result && !is_array($result) && ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))) {
			$datasets[(int)$row['publicdataset_id']] = $row['dataset_name'];
		}
		if (count($datasets) == 0) {
			?><div class="ui warning message">There are no public datasets yet. Create one on the <a href="admindownloads.php">Public datasets</a> page first</div><?
			return;
		}
		?>
		<div class="required field">
			<label>Dataset</label>
			<select name="publicdatasetid">
				<option value="">Select a dataset...</option>
				<? foreach ($datasets as $id => $name) { ?>
				<option value="<?=$id?>"><?=htmlspecialchars($name)?></option>
				<? } ?>
			</select>
		</div>
		<div class="required field">
			<label>Download name</label>
			<input type="text" name="publicdownloadname" maxlength="255">
		</div>
		<div class="field">
			<label>Description</label>
			<textarea name="publicdownloaddesc" rows="3"></textarea>
		</div>
		<?
	}


	/* -------------------------------------------- */
	/* ------- CreatePublicDownloadForExport ------ */
	/* -------------------------------------------- */
	/* creates the 'pending' public_downloads row for an export into a public dataset, from the fields
	   in PublicDownloadExportFields(). The export module fills in the file and marks it complete.
	   Returns the new publicdownload_id, or 0 (with an error shown) */
	function CreatePublicDownloadForExport($datasetid, $name, $desc) {
		if (!CanCreatePublicDownloads()) {
			Error("You do not have permission to create public downloads");
			return 0;
		}
		$datasetid = (int)$datasetid;
		$name = trim((string)$name);
		$desc = (string)$desc;

		$sqlstring = "select publicdataset_id from public_datasets where publicdataset_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $datasetid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$datasetid]);
		$found = ($result && (mysqli_num_rows($result) > 0));
		mysqli_stmt_close($stmt);
		if (!$found) {
			Error("Choose the public dataset to add the download to");
			return 0;
		}
		if ($name == "") {
			Error("The download name is required");
			return 0;
		}
		if (mb_strlen($name) > 255) {
			Error("The download name must be 255 characters or fewer");
			return 0;
		}

		$sqlstring = "insert into public_downloads (publicdataset_id, download_name, download_filename, download_desc, download_format, download_status) values (?, ?, '', ?, 'squirrel', 'pending')";
		$params = [$datasetid, $name, $desc];
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'iss', ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		$id = (int)mysqli_insert_id($GLOBALS['linki']);
		mysqli_stmt_close($stmt);
		if ($id < 1)
			Error("Unable to create the public download");
		return $id;
	}


	/* -------------------------------------------- */
	/* ------- LinkPublicDownloadExport ----------- */
	/* -------------------------------------------- */
	/* records the export that will create a public download. With $exportid 0 (the export couldn't be
	   queued), the pending download is deleted instead */
	function LinkPublicDownloadExport($publicdownloadid, $exportid) {
		$publicdownloadid = (int)$publicdownloadid;
		$exportid = (int)$exportid;
		if ($exportid > 0) {
			$sqlstring = "update public_downloads set export_id = ? where publicdownload_id = ?";
			$params = [$exportid, $publicdownloadid];
			$types = 'ii';
		}
		else {
			$sqlstring = "delete from public_downloads where publicdownload_id = ? and download_status = 'pending'";
			$params = [$publicdownloadid];
			$types = 'i';
		}
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, $types, ...$params);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $params);
		mysqli_stmt_close($stmt);
	}


	/* -------------------------------------------- */
	/* ------- GetPublicDownloadDir --------------- */
	/* -------------------------------------------- */
	/* the directory holding a public download's file: [downloaddir]/public/<publicdownload_id>.
	   Returns "" if the id or [downloaddir] is unusable */
	function GetPublicDownloadDir($publicdownloadid) {
		$publicdownloadid = (int)$publicdownloadid;
		$downloaddir = rtrim(trim($GLOBALS['cfg']['downloaddir'] ?? ''), "/");
		if (($publicdownloadid < 1) || ($downloaddir == ""))
			return "";
		return "$downloaddir/public/$publicdownloadid";
	}


	/* -------------------------------------------- */
	/* ------- HtmlTipEscape ---------------------- */
	/* -------------------------------------------- */
	/* escapes user data for the title of an 'htmltip' element (see includes_html.php). The browser
	   decodes the attribute once and the tooltip renders the result as HTML, so escape twice */
	function HtmlTipEscape($s) {
		return htmlspecialchars(htmlspecialchars((string)($s ?? ''), ENT_QUOTES), ENT_QUOTES);
	}


	/* -------------------------------------------- */
	/* ------- NFSPathError ----------------------- */
	/* -------------------------------------------- */
	/* Checks an NFS export destination, entered relative to [mountdir]. Returns '' if the path
	   is valid, or a short reason if not. Used by the live check (ajaxapi.php ValidatePath) and
	   the export submit (search.php) so they always agree.
	   Only the text is checked for escapes (no '.' or '..' components). The path is NOT resolved with
	   realpath(): production [mountdir] trees are symlinks to directories on other NFS mounts, so the
	   resolved path is often outside [mountdir] (decision 2026-12-03). This means a symlink a user
	   makes inside the mount is followed too; see N57 in doc/security-issues.md */
	function NFSPathError($nfsdir) {
		$p = trim($nfsdir ?? '');
		$mountdir = rtrim(trim($GLOBALS['cfg']['mountdir'] ?? ''), '/');

		if ($p == "") return "Pathname is blank";
		if (substr($p, 0, 1) != "/") return "Must begin with slash";
		if ($p == "/") return "Cannot be the root dir";
		if (strpos($p, " ") !== false) return "Cannot contain spaces";
		if (strpos($p, '\\') !== false) return "Contains backslash";
		foreach (explode("/", $p) as $part) {
			if (($part == ".") || ($part == "..")) return "Contains relative directory (.. or .)";
		}
		if ($mountdir == "") return "The mount directory is not set in the NiDB configuration";
		if (!file_exists("$mountdir$p")) return "Path does not exist";
		if (!is_dir("$mountdir$p")) return "Path is not a directory";
		return "";
	}


	/* -------------------------------------------- */
	/* ------- ViewablePathError ------------------ */
	/* -------------------------------------------- */
	/* returns '' if the current user may view $realfile (already passed through realpath()), otherwise
	   the reason it can't be viewed. Used by viewfile.php, viewimagefile.php, getfile.php, preview.php
	   and pipelinecontainers.php (via IsViewablePath()).
	   - [archivedir]: the file must belong to a real subject/study (<archivedir>/<UID>/<study #>/...), and
	     the user needs View Data on the study's project. Raw DICOM (a 'dicom' directory below the study,
	     or a .dcm file) also needs View PHI on the subject, since its headers hold PatientName/BirthDate (N88).
	     The archive is checked first, so this applies even if [archivedir] is inside another listed directory.
	   - [analysisdir], [analysisdirb], [groupanalysisdir]: any user with the PIPELINE user permission, and
	     admins (decision 2026-12-16; analyzed data is otherwise readable by every user, doc/permissions.md).
	     Checked before [mountdir], so an analysis directory inside the mount still needs PIPELINE.
	   - [mountdir]: any logged-in user (decision 2026-11-25).
	   Only directories from the config are trusted. pipelines.pipeline_directory used to be added to
	   the list, but users set that column, so any user could make any directory viewable (N68). A
	   pipeline's own directory is relative to [mountdir] (see IsValidPipelineDirectory() in
	   pipelines.php), so its files are already covered by mountdir */
	function ViewablePathError($realfile) {
		if (($realfile === false) || ($realfile == '')) { return "File does not exist"; }

		/* archive files: permission on the subject/study the file belongs to */
		$realarchive = realpath(trim($GLOBALS['cfg']['archivedir'] ?? ''));
		if (($realarchive !== false) && ($realarchive != '/') && (substr($realfile, 0, strlen($realarchive) + 1) === $realarchive . '/')) {
			$parts = explode('/', substr($realfile, strlen($realarchive) + 1));
			if ((count($parts) < 3) || ($parts[0] == '') || !ctype_digit($parts[1])) {
				return "This file is not part of a subject's study in the archive";
			}
			$uid = $parts[0];
			$studynum = (int)$parts[1];

			$sqlstring = "select c.project_id, a.subject_id from subjects a join enrollment c on c.subject_id = a.subject_id join studies b on b.enrollment_id = c.enrollment_id where a.uid = ? and b.study_num = ? limit 1";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'si', $uid, $studynum);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$uid, $studynum]);
			$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
			mysqli_stmt_close($stmt);
			if (!$row) {
				return "This file is not part of a subject's study in the archive";
			}

			$projectid = (int)$row['project_id'];
			$perms = GetCurrentUserProjectPermissions(array($projectid));
			if (!GetPerm($perms, 'viewdata', $projectid)) {
				return "You do not have permission to view this file (View Data is required on the study's project)";
			}

			/* raw DICOM headers hold PHI: View PHI on the subject (global to the subject, as in ValidateDicomRequest()) */
			$dirs = array_map('strtolower', array_slice($parts, 2, -1));
			$isdicom = in_array('dicom', $dirs, true) || (strtolower(pathinfo($realfile, PATHINFO_EXTENSION)) == 'dcm');
			if ($isdicom) {
				$sp = GetSubjectPermissions($row['subject_id']);
				if (!$sp['viewphi']) {
					return "You do not have permission to view this file (raw DICOM files also require View PHI on the subject)";
				}
			}
			return '';
		}

		/* the analysis directories first (they may be inside [mountdir]) */
		foreach (array('analysisdir', 'analysisdirb', 'groupanalysisdir', 'mountdir') as $key) {
			$realdir = realpath(trim($GLOBALS['cfg'][$key] ?? ''));
			/* skip unset/missing dirs, and never allow the filesystem root */
			if (($realdir === false) || ($realdir == '/')) { continue; }

			if (substr($realfile, 0, strlen($realdir) + 1) === $realdir . '/') {
				if (($key != 'mountdir') && !UserPermissionAllowed('PIPELINE'))
					return "You do not have permission to view analysis files (the Pipelines permission is required)";
				return '';
			}
		}
		return "This file is not within an archive, mount, or analysis directory";
	}


	/* -------------------------------------------- */
	/* ------- IsViewablePath --------------------- */
	/* -------------------------------------------- */
	/* true if the current user may view $realfile (see ViewablePathError()) */
	function IsViewablePath($realfile) {
		return (ViewablePathError($realfile) == '');
	}


	/* -------------------------------------------- */
	/* ------- RedirectTo (PRG) ------------------- */
	/* -------------------------------------------- */
	/* POST/Redirect/GET: discard any buffered page output and redirect to $url (a GET),
	   so refreshing or hitting Back re-GETs the target instead of re-submitting the form.
	   The page must have called ob_start() before emitting output for this to work. */
	function RedirectTo($url) {
		while (ob_get_level() > 0) ob_end_clean();
		header("Location: " . $url);
		exit;
	}


	/* -------------------------------------------- */
	/* ------- PasswordStamp ---------------------- */
	/* -------------------------------------------- */
	/* a fingerprint of the account's stored password, kept in the session as 'pwstamp'. When the password
	   changes, by any route, sessions holding the old fingerprint are ended (N92). $row is a users row with
	   user_id and password */
	function PasswordStamp($row) {
		return hash('sha256', (int)$row['user_id'] . '|' . (string)($row['password'] ?? ''));
	}


	/* -------------------------------------------- */
	/* ------- RefreshPasswordStamp --------------- */
	/* -------------------------------------------- */
	/* call after changing the password of $userid. If that is the logged-in user, this session stays
	   logged in, and only their other sessions end */
	function RefreshPasswordStamp($userid) {
		$userid = (int)$userid;
		if (($userid < 1) || ($userid != (int)($_SESSION['userid'] ?? 0))) return;
		$sqlstring = "select user_id, password from users where user_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $userid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userid]);
		$row = ($result) ? mysqli_fetch_array($result, MYSQLI_ASSOC) : null;
		mysqli_stmt_close($stmt);
		if ($row) $_SESSION['pwstamp'] = PasswordStamp($row);
	}


	/* -------------------------------------------- */
	/* ------- SessionAccountError ---------------- */
	/* -------------------------------------------- */
	/* returns '' if the logged-in account may keep using this session, otherwise the reason it must end:
	   the account no longer exists, was disabled or deleted, or its password was changed elsewhere (N92).
	   $row is the user's users row (user_id, password, user_enabled, user_deleted), or null */
	function SessionAccountError($row) {
		if (!$row || ((int)($row['user_enabled'] ?? 0) != 1) || ((int)($row['user_deleted'] ?? 0) == 1))
			return "This account is not active. Contact the NiDB administrator";

		$stamp = PasswordStamp($row);
		if (!isset($_SESSION['pwstamp']))
			$_SESSION['pwstamp'] = $stamp; /* logged in before this check existed */
		elseif (!hash_equals((string)$_SESSION['pwstamp'], $stamp))
			return "The password for this account was changed. Log in again";

		return "";
	}


	/* -------------------------------------------- */
	/* ------- EndSession ------------------------- */
	/* -------------------------------------------- */
	/* log the user out and send them to the login page with a message */
	function EndSession($message) {
		$_SESSION = array();
		if (session_status() === PHP_SESSION_ACTIVE)
			session_destroy();
		if (!headers_sent()) {
			/* a fresh, empty session just to carry the message to login.php */
			session_start();
			session_regenerate_id(true);
			$_SESSION['loginmessage'] = $message;
			RedirectTo("login.php");
		}
		echo htmlspecialchars($message) . ". <a href=\"login.php\">Login</a>";
		exit(0);
	}


	/* -------------------------------------------- */
	/* ------- ShowFlashMessage (PRG) -------------------- */
	/* -------------------------------------------- */
	/* Render and clear any HTML message stashed in $_SESSION['flash'] by a mutating action
	   before it redirected (see RedirectTo). Safe to call when no flash is present. */
	function ShowFlashMessage() {
		if (isset($_SESSION['flash']) && ($_SESSION['flash'] !== '')) {
			echo $_SESSION['flash'];
			unset($_SESSION['flash']);
		}
	}


	/* -------------------------------------------- */
	/* ------- AGGridScript ----------------------- */
	/* -------------------------------------------- */
	/* Print the script tag that loads ag-grid. Every page uses this, so they all run the same exact
	   version, and the browser refuses the file if it does not match the integrity hash. To upgrade,
	   change the version and the hash together:
	   curl -s <url> | openssl dgst -sha384 -binary | base64 -w0
	   This build has no legacy CSS themes: set the 'theme' grid option (agGrid.themeBalham, etc) */
	function AGGridScript() {
		?><script src="https://cdn.jsdelivr.net/npm/ag-grid-community@36.3.0/dist/ag-grid-community.min.noStyle.js" integrity="sha384-tFJTJV0RpbYo4o6kuQZqSJT2hKZSKstuBqURzDN2odsUkfw0yFVVhHX+q2hfK7jq" crossorigin="anonymous"></script><?
	}


	/* -------------------------------------------- */
	/* ------- UnlinkInstrumentItems -------------- */
	/* -------------------------------------------- */
	/* Call before deleting instrument items (and, with $instrumentid, before deleting the instrument),
	   so nothing is left pointing at rows that no longer exist. Observations linked to the items keep
	   their data: a blank observation_name/observation_instrument is filled in from the item and
	   instrument names, and the link is cleared, which makes them 'legacy' observations that can be
	   formalized again. The items' value-label maps are deleted, and remote-import mappings, surveys and
	   project checklist items that referenced them are set to NULL. Callers check permissions first */
	function UnlinkInstrumentItems($itemids, $instrumentid = 0) {
		$itemids = array_values(array_unique(array_filter(array_map('intval', (array)$itemids), function($id) { return $id > 0; })));
		$instrumentid = (int)$instrumentid;

		if (count($itemids) > 0) {
			$placeholders = implode(',', array_fill(0, count($itemids), '?'));
			$types = str_repeat('i', count($itemids));

			$sqlstring = "update observations o join instrument_items ii on o.instrumentitem_id = ii.instrumentitem_id join instruments ins on ii.instrument_id = ins.instrument_id set o.observation_name = if(o.observation_name is null or o.observation_name = '', ii.item_name, o.observation_name), o.observation_instrument = if(o.observation_instrument is null or o.observation_instrument = '', ins.instrument_name, o.observation_instrument), o.instrumentitem_id = null where ii.instrumentitem_id in ($placeholders)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, $types, ...$itemids);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $itemids);
			mysqli_stmt_close($stmt);

			foreach (array("delete from instrumentitem_map where instrumentitem_id in ($placeholders)", "update remoteimport_mapping set nidb_variable = null where nidb_variable in ($placeholders)") as $sqlstring) {
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, $types, ...$itemids);
				MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $itemids);
				mysqli_stmt_close($stmt);
			}
		}

		if ($instrumentid > 0) {
			foreach (array("update observation_surveys set instrument_id = null where instrument_id = ?", "update project_checklist set instrument_id = null where instrument_id = ?", "update remoteimport_mapping set nidb_instrument = null where nidb_instrument = ?") as $sqlstring) {
				$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
				mysqli_stmt_bind_param($stmt, 'i', $instrumentid);
				MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$instrumentid]);
				mysqli_stmt_close($stmt);
			}
		}
	}


	/* -------------------------------------------- */
	/* ------- DatabaseTableExists ---------------- */
	/* -------------------------------------------- */
	/* true if $table exists in the NiDB database. Uses information_schema because SHOW can't be prepared
	   on all MariaDB versions. Results are cached for the request */
	function DatabaseTableExists($table) {
		static $cache = array();
		$table = (string)$table;
		if ($table == "")
			return false;
		if (!isset($cache[$table])) {
			$sqlstring = "select table_name from information_schema.tables where table_schema = database() and table_name = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 's', $table);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$table]);
			$cache[$table] = (mysqli_num_rows($result) > 0);
			mysqli_stmt_close($stmt);
		}
		return $cache[$table];
	}


	/* -------------------------------------------- */
	/* ------- ValidTzOffset ---------------------- */
	/* -------------------------------------------- */
	/* returns a UTC offset in the "+HH:MM" / "-HH:MM" form the browser sends, or null if blank or malformed */
	function ValidTzOffset($tzoffset) {
		$tzoffset = trim((string)$tzoffset);
		return preg_match('/^[+-]\d{2}:\d{2}$/', $tzoffset) ? $tzoffset : null;
	}


	/* -------------------------------------------- */
	/* ------- ValidDOB --------------------------- */
	/* -------------------------------------------- */
	function ValidDOB($dob) {
		if (($dobUnix = strtotime($dob)) === false)
			return false;
		if (in_array($dob, array("0000-00-00", "0000-01-01", "1000-01-01", "1776-07-04", "1900-01-01")))
			return false;
		
		return true;
	}


	/* -------------------------------------------- */
	/* ------- preg_quote2 ------------------------ */
	/* -------------------------------------------- */
	function preg_quote2($s) {
		$s = str_replace('\\', '\\\\', $s);
		$s = str_replace('.', '\\.', $s);
		$s = str_replace('?', '\\?', $s);
		$s = str_replace('[', '\\[', $s);
		$s = str_replace('^', '\\^', $s);
		$s = str_replace(']', '\\]', $s);
		$s = str_replace('$', '\\$', $s);
		$s = str_replace('(', '\\(', $s);
		$s = str_replace(')', '\\)', $s);
		$s = str_replace('{', '\\{', $s);
		$s = str_replace('}', '\\}', $s);
		$s = str_replace('=', '\\=', $s);
		$s = str_replace('!', '\\!', $s);
		$s = str_replace('<', '\\<', $s);
		$s = str_replace('>', '\\>', $s);
		$s = str_replace('|', '\\|', $s);
		$s = str_replace(':', '\\:', $s);
		$s = str_replace('-', '\\-', $s);
		return $s;
	}


	/* -------------------------------------------- */
	/* ------- StoreFileToSQL --------------------- */
	/* -------------------------------------------- */
	function StoreFileToSQL($filename, $filecontenttype, $fileblob, $filesize) {
		$filesize = (int)$filesize;
		$sqlstring = "insert into files (file_name, file_contenttype, file_blob, file_size, file_date) values (?, ?, ?, ?, now())";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'sssi', $filename, $filecontenttype, $fileblob, $filesize);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($filename, $filecontenttype, '(blob)', $filesize));
		$fileid = mysqli_insert_id($GLOBALS['linki']);
		mysqli_stmt_close($stmt);
		
		return $fileid;
	}


	/* -------------------------------------------- */
	/* ------- DeleteFileFromSQL ------------------ */
	/* -------------------------------------------- */
	function DeleteFileFromSQL($fileid) {
		$fileid = (int)$fileid;
		$sqlstring = "delete from files where file_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $fileid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($fileid));
		mysqli_stmt_close($stmt);
	}


	/* -------------------------------------------- */
	/* ------- GetFileInfoFromSQL ----------------- */
	/* -------------------------------------------- */
	function GetFileInfoFromSQL($fileid) {
		$fileid = (int)$fileid;
		$sqlstring = "select file_name, file_contenttype, file_size, file_date from files where file_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $fileid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($fileid));
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$filename = $row['file_name'] ?? '';
		$filecontenttype = $row['file_contenttype'] ?? '';
		$filesize = $row['file_size'] ?? 0;
		$filedate = $row['file_date'] ?? '';

		return array($filename, $filecontenttype, $filesize, $filedate);
	}


	/* -------------------------------------------- */
	/* ------- GetFileFromSQL --------------------- */
	/* -------------------------------------------- */
	function GetFileFromSQL($fileid) {
		$fileid = (int)$fileid;
		$sqlstring = "select * from files where file_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'i', $fileid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($fileid));
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		mysqli_stmt_close($stmt);
		$filename = $row['file_name'];
		$filecontenttype = $row['file_contenttype'];
		$fileblob = base64_decode($row['file_blob']);
		$filesize = $row['file_size'];
		$filedate = $row['file_date'];

		return array($filename, $filecontenttype, $fileblob, $filesize, $filedate);
	}


	/* -------------------------------------------- */
	/* ------- DisplaySettings -------------------- */
	/* -------------------------------------------- */
	/* $extratabs: optional array of 'tabid' => array('label' => ..., 'render' => callable) for
	   page-specific tabs appended after the built-in ones (e.g. settings.php's system message) */
	function DisplaySettings($returnpage, $extratabs = array()) {

		/* load the actual .cfg file */
		$GLOBALS['cfg'] = LoadConfig();
	
		/* PHP 8.1+ mysqli throws mysqli_sql_exception on a failed connect (the old
		   `or $dbconnect = false` idiom no longer fires), so catch it explicitly. */
		$dbconnect = true;
		try {
			$L = mysqli_connect($GLOBALS['cfg']['mysqlhost'] ?? '', $GLOBALS['cfg']['mysqluser'] ?? '', $GLOBALS['cfg']['mysqlpassword'] ?? '', $GLOBALS['cfg']['mysqldatabase'] ?? '');
			if ($L) mysqli_close($L);
		} catch (Throwable $e) { $dbconnect = false; }

		
		$firstsetup = false;
		if ((($GLOBALS['cfg']['cfgpath'] ?? '') == "") && ($returnpage == "setup")) {
			echo "config file does not exist, and return page is setup.php. <b>This is a first time setup</b>";
			$firstsetup = true;
			PrintVariable($GLOBALS['cfg']);
		}
		
		/* set default values if they're not set in the config */

		if ((isset($GLOBALS['cfg']['moduleauditthreads'])) && ($GLOBALS['cfg']['moduleauditthreads'] != "")) { $moduleauditthreads = $GLOBALS['cfg']['moduleauditthreads']; } else { $moduleauditthreads = "1"; }
		if ((isset($GLOBALS['cfg']['modulebackupthreads'])) && ($GLOBALS['cfg']['modulebackupthreads'] != "")) { $modulebackupthreads = $GLOBALS['cfg']['modulebackupthreads']; } else { $modulebackupthreads = "1"; }
		if ((isset($GLOBALS['cfg']['moduleexportnonimagingthreads'])) && ($GLOBALS['cfg']['moduleexportnonimagingthreads'] != "")) { $moduleexportnonimagingthreads = $GLOBALS['cfg']['moduleexportnonimagingthreads']; } else { $moduleexportnonimagingthreads = "1"; }
		if ((isset($GLOBALS['cfg']['moduleexportthreads'])) && ($GLOBALS['cfg']['moduleexportthreads'] != "")) { $moduleexportthreads = $GLOBALS['cfg']['moduleexportthreads']; } else { $moduleexportthreads = "2"; }
		if ((isset($GLOBALS['cfg']['modulefileiothreads'])) && ($GLOBALS['cfg']['modulefileiothreads'] != "")) { $modulefileiothreads = $GLOBALS['cfg']['modulefileiothreads']; } else { $modulefileiothreads = "1"; }
		if ((isset($GLOBALS['cfg']['moduleimportthreads'])) && ($GLOBALS['cfg']['moduleimportthreads'] != "")) { $moduleimportthreads = $GLOBALS['cfg']['moduleimportthreads']; } else { $moduleimportthreads = "1"; }
		if ((isset($GLOBALS['cfg']['moduleimportuploadedthreads'])) && ($GLOBALS['cfg']['moduleimportuploadedthreads'] != "")) { $moduleimportuploadedthreads = $GLOBALS['cfg']['moduleimportuploadedthreads']; } else { $moduleimportuploadedthreads = "1"; }
		if ((isset($GLOBALS['cfg']['modulemaintenancethreads'])) && ($GLOBALS['cfg']['modulemaintenancethreads'] != "")) { $modulemaintenancethreads = $GLOBALS['cfg']['modulemaintenancethreads']; } else { $modulemaintenancethreads = "1"; }
		if ((isset($GLOBALS['cfg']['moduleminipipelinethreads'])) && ($GLOBALS['cfg']['moduleminipipelinethreads'] != "")) { $moduleminipipelinethreads = $GLOBALS['cfg']['moduleminipipelinethreads']; } else { $moduleminipipelinethreads = "4"; }
		if ((isset($GLOBALS['cfg']['modulemriqathreads'])) && ($GLOBALS['cfg']['modulemriqathreads'] != "")) { $modulemriqathreads = $GLOBALS['cfg']['modulemriqathreads']; } else { $modulemriqathreads = "4"; }
		if ((isset($GLOBALS['cfg']['modulepipelinethreads'])) && ($GLOBALS['cfg']['modulepipelinethreads'] != "")) { $modulepipelinethreads = $GLOBALS['cfg']['modulepipelinethreads']; } else { $modulepipelinethreads = "4"; }
		if ((isset($GLOBALS['cfg']['moduleqcthreads'])) && ($GLOBALS['cfg']['moduleqcthreads'] != "")) { $moduleqcthreads = $GLOBALS['cfg']['moduleqcthreads']; } else { $moduleqcthreads = "2"; }
		if ((isset($GLOBALS['cfg']['moduleuploadthreads'])) && ($GLOBALS['cfg']['moduleuploadthreads'] != "")) { $moduleuploadthreads = $GLOBALS['cfg']['moduleuploadthreads']; } else { $moduleuploadthreads = "1"; }
		if ((isset($GLOBALS['cfg']['mysqldatabase'])) && ($GLOBALS['cfg']['mysqldatabase'] != "")) { $mysqldatabase = $GLOBALS['cfg']['mysqldatabase']; } else { $mysqldatabase = "nidb"; }
		if ((isset($GLOBALS['cfg']['mysqlhost'])) && ($GLOBALS['cfg']['mysqlhost'] != "")) { $mysqlhost = $GLOBALS['cfg']['mysqlhost']; } else { $mysqlhost = "localhost"; }
		if ((isset($GLOBALS['cfg']['mysqlpassword'])) && ($GLOBALS['cfg']['mysqlpassword'] != "")) { $mysqlpassword = $GLOBALS['cfg']['mysqlpassword']; } else { $mysqlpassword = "password"; }
		if ((isset($GLOBALS['cfg']['mysqluser'])) && ($GLOBALS['cfg']['mysqluser'] != "")) { $mysqluser = $GLOBALS['cfg']['mysqluser']; } else { $mysqluser = "nidb"; }

		if ((isset($GLOBALS['cfg']['analysisdir'])) && ($GLOBALS['cfg']['analysisdir'] != "")) { $analysisdir = $GLOBALS['cfg']['analysisdir']; } else { $analysisdir = "/nidb/data/pipeline"; }
		if ((isset($GLOBALS['cfg']['analysisdirb'])) && ($GLOBALS['cfg']['analysisdirb'] != "")) { $analysisdirb = $GLOBALS['cfg']['analysisdirb']; } else { $analysisdirb = "/nidb/data/pipelineb"; }
		if ((isset($GLOBALS['cfg']['archivedir'])) && ($GLOBALS['cfg']['archivedir'] != "")) { $archivedir = $GLOBALS['cfg']['archivedir']; } else { $archivedir = "/nidb/data/archive"; }
		/* storage tiers (archivedir1..archivedir4): optional, blank when unconfigured */
		$archivedir1 = $GLOBALS['cfg']['archivedir1'] ?? "";
		$archivedir2 = $GLOBALS['cfg']['archivedir2'] ?? "";
		$archivedir3 = $GLOBALS['cfg']['archivedir3'] ?? "";
		$archivedir4 = $GLOBALS['cfg']['archivedir4'] ?? "";
		if ((isset($GLOBALS['cfg']['backupdir'])) && ($GLOBALS['cfg']['backupdir'] != "")) { $backupdir = $GLOBALS['cfg']['backupdir']; } else { $backupdir = "/nidb/data/backup"; }
		if ((isset($GLOBALS['cfg']['clusteranalysisdir'])) && ($GLOBALS['cfg']['clusteranalysisdir'] != "")) { $clusteranalysisdir = $GLOBALS['cfg']['clusteranalysisdir']; } else { $clusteranalysisdir = "/nidb/data/pipeline"; }
		if ((isset($GLOBALS['cfg']['clusteranalysisdirb'])) && ($GLOBALS['cfg']['clusteranalysisdirb'] != "")) { $clusteranalysisdirb = $GLOBALS['cfg']['clusteranalysisdirb']; } else { $clusteranalysisdirb = "/nidb/data/pipelineb"; }
		if ((isset($GLOBALS['cfg']['deleteddir'])) && ($GLOBALS['cfg']['deleteddir'] != "")) { $deleteddir = $GLOBALS['cfg']['deleteddir']; } else { $deleteddir = "/nidb/data/deleted"; }
		if ((isset($GLOBALS['cfg']['downloaddir'])) && ($GLOBALS['cfg']['downloaddir'] != "")) { $downloaddir = $GLOBALS['cfg']['downloaddir']; } else { $downloaddir = "/nidb/data/download"; }
		if ((isset($GLOBALS['cfg']['exportdir'])) && ($GLOBALS['cfg']['exportdir'] != "")) { $exportdir = $GLOBALS['cfg']['exportdir']; } else { $exportdir = "/nidb/data/ftp"; }
		if ((isset($GLOBALS['cfg']['groupanalysisdir'])) && ($GLOBALS['cfg']['groupanalysisdir'] != "")) { $groupanalysisdir = $GLOBALS['cfg']['groupanalysisdir']; } else { $groupanalysisdir = "/nidb/data/pipelinegroup"; }
		if ((isset($GLOBALS['cfg']['importdir'])) && ($GLOBALS['cfg']['importdir'] != "")) { $importdir = $GLOBALS['cfg']['importdir']; } else { $importdir = "/nidb/data/import"; }
		if ((isset($GLOBALS['cfg']['incomingdir'])) && ($GLOBALS['cfg']['incomingdir'] != "")) { $incomingdir = $GLOBALS['cfg']['incomingdir']; } else { $incomingdir = "/nidb/data/dicomincoming"; }
		if ((isset($GLOBALS['cfg']['lockdir'])) && ($GLOBALS['cfg']['lockdir'] != "")) { $lockdir = $GLOBALS['cfg']['lockdir']; } else { $lockdir = "/nidb/lock"; }
		if ((isset($GLOBALS['cfg']['logdir'])) && ($GLOBALS['cfg']['logdir'] != "")) { $logdir = $GLOBALS['cfg']['logdir']; } else { $logdir = "/nidb/logs"; }
		if ((isset($GLOBALS['cfg']['mountdir'])) && ($GLOBALS['cfg']['mountdir'] != "")) { $mountdir = $GLOBALS['cfg']['mountdir']; } else { $mountdir = "/nidb/mount"; }
		if ((isset($GLOBALS['cfg']['nidbdir'])) && ($GLOBALS['cfg']['nidbdir'] != "")) { $nidbdir = $GLOBALS['cfg']['nidbdir']; } else { $nidbdir = "/nidb"; }
		if ((isset($GLOBALS['cfg']['packageimportdir'])) && ($GLOBALS['cfg']['packageimportdir'] != "")) { $packageimportdir = $GLOBALS['cfg']['packageimportdir']; } else { $packageimportdir = "/nidb/data/packageimport"; }
		if ((isset($GLOBALS['cfg']['problemdir'])) && ($GLOBALS['cfg']['problemdir'] != "")) { $problemdir = $GLOBALS['cfg']['problemdir']; } else { $problemdir = "/nidb/data/problem"; }
		if ((isset($GLOBALS['cfg']['qcmoduledir'])) && ($GLOBALS['cfg']['qcmoduledir'] != "")) { $qcmoduledir = $GLOBALS['cfg']['qcmoduledir']; } else { $qcmoduledir = "/nidb/qcmodules"; }
		if ((isset($GLOBALS['cfg']['tmpdir'])) && ($GLOBALS['cfg']['tmpdir'] != "")) { $tmpdir = $GLOBALS['cfg']['tmpdir']; } else { $tmpdir = "/nidb/data/tmp"; }
		if ((isset($GLOBALS['cfg']['uploaddir'])) && ($GLOBALS['cfg']['uploaddir'] != "")) { $uploaddir = $GLOBALS['cfg']['uploaddir']; } else { $uploaddir = "/nidb/data/upload"; }
		if ((isset($GLOBALS['cfg']['uploadeddir'])) && ($GLOBALS['cfg']['uploadeddir'] != "")) { $uploadeddir = $GLOBALS['cfg']['uploadeddir']; } else { $uploadeddir = "/nidb/data/uploaded"; }
		if ((isset($GLOBALS['cfg']['uploadstagingdir'])) && ($GLOBALS['cfg']['uploadstagingdir'] != "")) { $uploadstagingdir = $GLOBALS['cfg']['uploadstagingdir']; } else { $uploadstagingdir = "/nidb/data/uploadstaging"; }
		if ((isset($GLOBALS['cfg']['webdir'])) && ($GLOBALS['cfg']['webdir'] != "")) { $webdir = $GLOBALS['cfg']['webdir']; } else { $webdir = "/var/www/html"; }
		
		?>
		<div class="ui fluid container" style="padding: 0 5em"> <!-- fluid: full page width, so the wide settings table has room -->
			<div class="ui top attached tabular menu" id="settingstabs">
				<a class="active item" data-tab="settings"><i class="green cogs icon"></i> NiDB Settings</a>
				<a class="item" data-tab="phpvars">PHP Variables</a>
				<a class="item" data-tab="cron">Scheduled cron jobs</a>
				<? foreach ($extratabs as $tabid => $tab) { ?>
				<a class="item" data-tab="<?=htmlspecialchars($tabid)?>"><?=htmlspecialchars($tab['label'])?></a>
				<? } ?>
			</div>
			<div class="ui bottom attached active tab segment" data-tab="settings">
					<span style="font-weight: normal">Reading from config file <div class="ui large label"><tt><?=htmlspecialchars($GLOBALS['cfg']['cfgpath'] ?? '')?></tt></div></span>
			
					<? if ($returnpage == "settings") { ?>
					<form name="configform" method="post" action="settings.php" class="ui form">
					<?=CSRFTokenField()?>
					<? } elseif ($returnpage == "setup") { ?>
					<form name="configform" method="post" action="setup.php" class="ui form">
					<input type="hidden" name="step" value="setupcomplete">
					<?=CSRFTokenField()?>
					<? } ?>
					<input type="hidden" name="action" value="updateconfig">
					<style>
						/* light purple highlight on the hovered setting; section header rows (td.active) are left alone */
						#settingstable tbody tr:hover > td:not(.active) { background-color: #ede4f7 !important; }
					</style>
					<table class="ui very compact top attached celled table" id="settingstable">
						<thead>
							<tr>
								<th class="ui inverted header" style="background-color: #666">Variable</th>
								<th class="ui inverted header" style="background-color: #666">Value</th>
								<th class="ui inverted header" style="background-color: #666">Valid?</th>
								<th class="ui inverted header" style="background-color: #666">Description</th>
							</tr>
						</thead>
						<tr>
							<td colspan="4" class="active"><h3>Debug</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">debug</td>
							<td><input type="checkbox" name="debug" value="1" <? if (!empty($GLOBALS['cfg']['debug'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Enable debugging for the PHP pages. Will display all SQL statements.</td>
						</tr>
						<tr>
							<td class="right aligned tt">hideerrors</td>
							<td><input type="checkbox" name="hideerrors" value="1" <? if (!empty($GLOBALS['cfg']['hideerrors'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Hide the details of a SQL error from users, and show a general message instead. Always leave checked on production systems for security purposes!</td>
						</tr>
						
						<tr>
							<td colspan="4" class="active"><h3>Database</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">mysqlhost</td>
							<td><input type="text" name="mysqlhost" value="<?=htmlspecialchars($mysqlhost ?? '')?>" size="100"></td>
							<td class="center aligned"><? if ($dbconnect) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Database hostname (should be <code>localhost</code> or <code>127.0.0.1</code> unless the database is running on a different server than the website)</td>
						</tr>
						<tr>
							<td class="right aligned tt">mysqluser</td>
							<td><input type="text" name="mysqluser" value="<?=htmlspecialchars($mysqluser ?? '')?>"></td>
							<td class="center aligned"><? if ($dbconnect) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Database username</td>
						</tr>
						<tr>
							<td class="right aligned tt">mysqlpassword</td>
							<td><input type="password" name="mysqlpassword" value="<?=htmlspecialchars($mysqlpassword ?? '')?>"></td>
							<td class="center aligned"><? if ($dbconnect) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Database password</td>
						</tr>
						<tr>
							<td class="right aligned tt">mysqldatabase</td>
							<td><input type="text" name="mysqldatabase" value="<?=htmlspecialchars($mysqldatabase ?? '')?>"></td>
							<td class="center aligned"><? if ($dbconnect) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Database (default is <tt>nidb</tt>)</td>
						</tr>
						<tr>
							<td class="right aligned tt">mysqlclusteruser</td>
							<td><input type="text" name="mysqlclusteruser" value="<?=htmlspecialchars($GLOBALS['cfg']['mysqlclusteruser'] ?? '')?>"></td>
							<td class="center aligned"><? if ($dbconnect) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Cluster database username -  this user has insert-only permissions for certain pipeline tables</td>
						</tr>
						<tr>
							<td class="right aligned tt">mysqlclusterpassword</td>
							<td><input type="password" name="mysqlclusterpassword" value="<?=htmlspecialchars($GLOBALS['cfg']['mysqlclusterpassword'] ?? '')?>"></td>
							<td class="center aligned"><? if ($dbconnect) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Cluster database password</td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>Modules<br><span class="tiny">Maximum number of threads allowed. Some modules cannot be multi-threaded</span></h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">modulefileiothreads</td>
							<td><input type="number" name="modulefileiothreads" value="1" disabled></td>
							<td></td>
							<td><b>fileio</b> module. Not multi-threaded</td>
						</tr>
						<tr>
							<td class="right aligned tt">moduleexportthreads</td>
							<td><input type="number" name="moduleexportthreads" value="<?=htmlspecialchars($moduleexportthreads ?? '')?>"></td>
							<td></td>
							<td><b>export</b> module. Recommended is 2</td>
						</tr>
						<tr>
							<td class="right aligned tt">moduleexportnonimagingthreads</td>
							<td><input type="number" name="moduleexportnonimagingthreads" value="<?=htmlspecialchars($moduleexportnonimagingthreads ?? '')?>"></td>
							<td></td>
							<td><b>exportnonimaging</b> module. Recommended is 1</td>
						</tr>
						<tr>
							<td class="right aligned tt">moduleimportthreads</td>
							<td><input type="number" name="moduleimportthreads" value="1" disabled></td>
							<td></td>
							<td><b>import</b> module. Not multi-threaded</td>
						</tr>
						<tr>
							<td class="right aligned tt">modulemriqathreads</td>
							<td><input type="number" name="modulemriqathreads" value="<?=htmlspecialchars($modulemriqathreads ?? '')?>"></td>
							<td></td>
							<td><b>mriqa</b> module. Recommended is 4</td>
						</tr>
						<tr>
							<td class="right aligned tt">modulepipelinethreads</td>
							<td><input type="number" name="modulepipelinethreads" value="<?=htmlspecialchars($modulepipelinethreads ?? '')?>"></td>
							<td></td>
							<td><b>pipeline</b> module. Recommended is 4</td>
						</tr>
						<tr>
							<td class="right aligned tt">moduleimportuploadedthreads</td>
							<td><input type="number" name="moduleimportuploadedthreads" value="1" disabled></td>
							<td></td>
							<td><b>importuploaded</b> module. Not multi-threaded.</td>
						</tr>
						<tr>
							<td class="right aligned tt">moduleqcthreads</td>
							<td><input type="number" name="moduleqcthreads" value="<?=htmlspecialchars($moduleqcthreads ?? '')?>"></td>
							<td></td>
							<td><b>qc</b> module. Recommended is 2</td>
						</tr>
						<tr>
							<td class="right aligned tt">moduleuploadthreads</td>
							<td><input type="number" name="moduleuploadthreads" value="<?=htmlspecialchars($moduleuploadthreads ?? '')?>"></td>
							<td></td>
							<td><b>upload</b> module. Recommended is 1</td>
						</tr>
						<tr>
							<td class="right aligned tt">modulebackupthreads</td>
							<td><input type="number" name="modulebackupthreads" value="1" disabled></td>
							<td></td>
							<td><b>backup</b> module. Not multi-threaded</td>
						</tr>
						<tr>
							<td class="right aligned tt">moduleauditthreads</td>
							<td><input type="number" name="moduleauditthreads" value="<?=htmlspecialchars($moduleauditthreads ?? '')?>"></td>
							<td></td>
							<td><b>audit</b> module. Recommended is 1</td>
						</tr>
						<tr>
							<td class="right aligned tt">moduleminipipelinethreads</td>
							<td><input type="number" name="moduleminipipelinethreads" value="<?=htmlspecialchars($moduleminipipelinethreads ?? '')?>"></td>
							<td></td>
							<td><b>minipipeline</b> module. Recommended is 4</td>
						</tr>
						<tr>
							<td class="right aligned tt">modulemaintenancethreads</td>
							<td><input type="number" name="modulemaintenancethreads" value="<?=htmlspecialchars($modulemaintenancethreads ?? '')?>"></td>
							<td></td>
							<td><b>maintenance</b> module. Recommended is 1</td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>Email &nbsp; &nbsp;<button type="submit" form="testemailform" class="ui compact yellow button">Send test email</button></h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">emailusername</td>
							<td><input type="text" name="emailusername" value="<?=htmlspecialchars($GLOBALS['cfg']['emailusername'] ?? '')?>"></td>
							<td></td>
							<td>Username to login to the gmail account. Used for sending emails only</td>
						</tr>
						<tr>
							<td class="right aligned tt">emailpassword</td>
							<td><input type="password" name="emailpassword" value="<?=htmlspecialchars($GLOBALS['cfg']['emailpassword'] ?? '')?>"></td>
							<td></td>
							<td>email account password</td>
						</tr>
						<tr>
							<td class="right aligned tt">emailserver</td>
							<td><input type="text" name="emailserver" value="<?=htmlspecialchars($GLOBALS['cfg']['emailserver'] ?? '')?>"></td>
							<td></td>
							<td>SMTP server for sending email, for example <code>smtp.example.org</code>. Use <code>ssl://</code> in front of the name for servers that require implicit SSL. Set <tt>emailusername</tt>/<tt>emailpassword</tt> only if the server requires a login</td>
						</tr>
						<tr>
							<td class="right aligned tt">emailport</td>
							<td><input type="number" name="emailport" value="<?=htmlspecialchars($GLOBALS['cfg']['emailport'] ?? '')?>"></td>
							<td></td>
							<td>Email server port. For gmail, it should be <code>587</code></td>
						</tr>
						<tr>
							<td class="right aligned tt">emailfrom</td>
							<td><input type="email" name="emailfrom" value="<?=htmlspecialchars($GLOBALS['cfg']['emailfrom'] ?? '')?>"></td>
							<td></td>
							<td>Email return address</td>
						</tr>
						<tr>
							<td class="right aligned tt">emailonerror</td>
							<td><input type="checkbox" name="emailonerror" value="1" <? if (!empty($GLOBALS['cfg']['emailonerror'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Send an email to the administrator for each SQL error. With or without this, errors are stored in the <code>error_log</code> table.</td>
						</tr>
						<tr>
							<td colspan="4" class="active"><h3>Site options</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">adminemail</td>
							<td><input type="text" name="adminemail" value="<?=htmlspecialchars($GLOBALS['cfg']['adminemail'] ?? '')?>"></td>
							<td></td>
							<td>Administrator's email. Displayed for error messages and other system activities</td>
						</tr>
						<tr>
							<td class="right aligned tt">siteurl</td>
							<td><input type="text" name="siteurl" value="<?=htmlspecialchars($GLOBALS['cfg']['siteurl'] ?? '')?>"></td>
							<td></td>
							<td>Full URL of the NiDB website</td>
						</tr>
						<tr>
							<td class="right aligned tt">version</td>
							<td><input type="text" name="version" value="<?=htmlspecialchars(GetNiDBVersion() ?? '')?>" readonly></td>
							<td></td>
							<td>NiDB version. Automatically populated</td>
						</tr>
						<tr>
							<td class="right aligned tt">sitename</td>
							<td><input type="text" name="sitename" value="<?=htmlspecialchars($GLOBALS['cfg']['sitename'] ?? '')?>"></td>
							<td></td>
							<td>Displayed on NiDB main page and some email notifications</td>
						</tr>
						<tr>
							<td class="right aligned tt">sitecolor</td>
							<td><input type="color" name="sitecolor" value="<?=htmlspecialchars($GLOBALS['cfg']['sitecolor'] ?? '')?>"></td>
							<td></td>
							<td>Hex code for color in the upper left of the menu</td>
						</tr>
						<tr>
							<td class="right aligned tt">ispublic</td>
							<td><input type="checkbox" name="ispublic" value="1" <? if (!empty($GLOBALS['cfg']['ispublic'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Selected if this installation is on a public server and only has port 80 open</td>
						</tr>
						<tr>
							<td class="right aligned tt">sitetype</td>
							<td><input type="text" name="sitetype" value="<?=htmlspecialchars($GLOBALS['cfg']['sitetype'] ?? '')?>"></td>
							<td></td>
							<td>Options are local, public, or commercial</td>
						</tr>
						<tr>
							<td class="right aligned tt">allowphi</td>
							<td><input type="checkbox" name="allowphi" value="1" <? if (!empty($GLOBALS['cfg']['allowphi'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Checked to allow PHI (name, DOB) on server. Unchecked to remove all PHI by default (replace name with 'Anonymous' and DOB with only year)</td>
						</tr>
						<tr>
							<td class="right aligned tt">uploadsizelimit</td>
							<td>
								<div class="ui right labeled fluid input">
									<input type="text" name="uploadsizelimit" value="<?=htmlspecialchars($GLOBALS['cfg']['uploadsizelimit'] ?? '')?>">
									<div class="ui label">MB</div>
								</div>
							</td>
							<td></td>
							<td>Upload size limit in megabytes (MB). Current PHP upload filesize limit [upload_max_filesize] is <?=get_cfg_var('upload_max_filesize')?> and max POST size [post_max_size] is <?=get_cfg_var('post_max_size')?></td>
						</tr>
						<tr>
							<td class="right aligned tt">displayrecentstudies</td>
							<td><input type="checkbox" name="displayrecentstudies" value="1" <? if (!empty($GLOBALS['cfg']['displayrecentstudies'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Display recently collected studies on the Home page</td>
						</tr>
						<tr>
							<td class="right aligned tt">displayrecentstudydays</td>
							<td><input type="text" name="displayrecentstudydays" value="<?=htmlspecialchars($GLOBALS['cfg']['displayrecentstudydays'] ?? '')?>"></td>
							<td></td>
							<td>Number of days to display of recently collected studies on the Home page</td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>Features</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">enableremoteconn</td>
							<td><input type="checkbox" name="enableremoteconn" value="1" <? if (!empty($GLOBALS['cfg']['enableremoteconn'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Allow this server to send data to remote NiDB servers</td>
						</tr>
						<tr>
							<td class="right aligned tt">enablecalendar</td>
							<td><input type="checkbox" name="enablecalendar" value="1" <? if (!empty($GLOBALS['cfg']['enablecalendar'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Enable the calendar</td>
						</tr>
						<tr>
							<td class="right aligned tt">enablepipelines</td>
							<td><input type="checkbox" name="enablepipelines" value="1" <? if (!empty($GLOBALS['cfg']['enablepipelines'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Enable pipelines</td>
						</tr>
						<tr>
							<td class="right aligned tt">enabledatamenu</td>
							<td><input type="checkbox" name="enabledatamenu" value="1" <? if (!empty($GLOBALS['cfg']['enabledatamenu'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Enable the main Data menu</td>
						</tr>
						<tr>
							<td class="right aligned tt">enablerdoc</td>
							<td><input type="checkbox" name="enablerdoc" value="1" <? if (!empty($GLOBALS['cfg']['enablerdoc'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Enable RDoCdb (NIMH Data Archive - NDA) features</td>
						</tr>
						<tr>
							<td class="right aligned tt">enablepublicdownloads</td>
							<td><input type="checkbox" name="enablepublicdownloads" value="1" <? if (!empty($GLOBALS['cfg']['enablepublicdownloads'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Enable public downloads</td>
						</tr>
						<tr>
							<td class="right aligned tt">enablewebexport</td>
							<td><input type="checkbox" name="enablewebexport" value="1" <? if (!empty($GLOBALS['cfg']['enablewebexport'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Allow this server to export data to downloadable web links</td>
						</tr>
						<tr>
							<td class="right aligned tt">enablebackup</td>
							<td><input type="checkbox" name="enablebackup" value="1" <? if (!empty($GLOBALS['cfg']['enablebackup'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Enable automatic copying of newly archived data to the backup directory. Backup directory is currently <code><?=htmlspecialchars($GLOBALS['cfg']['backupdir'] ?? '')?></code>. </td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>Security</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">setupips</td>
							<td><input type="text" name="setupips" value="<?=htmlspecialchars($GLOBALS['cfg']['setupips'] ?? '')?>"></td>
							<td></td>
							<td>Comma separated list of IP addresses from which the setup and update functionality can be accessed. Example <code>127.0.0.1, 10.24.1.1</code> Your current IP address is <code><?=$_SERVER['REMOTE_ADDR']?></code></td>
						</tr>
						<tr>
							<td class="right aligned tt">allowselfsignup</td>
							<td><input type="checkbox" name="allowselfsignup" value="1" <? if (($GLOBALS['cfg']['allowselfsignup'] ?? '0') == '1') { echo "checked"; } ?>></td>
							<td></td>
							<td>Allow people to sign up on the signup page. Off unless checked. A signup has no access of any kind: the person verifies their email address and chooses a password, then an admin approves or rejects it on the <b>Pending Signups</b> tab of the users page (the <code>adminemail</code> address is notified). Signups that aren't approved are deleted after 7 days. Turning this off also stops outstanding verification links from working</td>
						</tr>
						<tr>
							<td class="right aligned tt">allowselfsignupdomains</td>
							<td><input type="text" name="allowselfsignupdomains" value="<?=htmlspecialchars($GLOBALS['cfg']['allowselfsignupdomains'] ?? '')?>"></td>
							<td></td>
							<td>Only allow signups from these email domains (comma separated, exact match, e.g. <code>hhchealth.org, uconn.edu</code>). Blank allows any domain. Other addresses see the same message as everyone else, and nothing is emailed to them</td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>Backup</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">backupsize</td>
							<td>
								<div class="ui right labeled fluid input">
									<input type="text" name="backupsize" value="<?=htmlspecialchars($GLOBALS['cfg']['backupsize'] ?? '')?>">
									<div class="ui label">GB</div>
								</div>
							</td>
							<td></td>
							<td>
								Number of GB in the backup directory before a tape is written. This should be relative to the tape size. [1 GB = 1,000,000,000 bytes]
								<div class="ui green label" title="LTO-10 36000<br>LTO-9 18000<br>LTO-8 12000<br>LTO-7 6000<br>LTO-6 2500<br>LTO-5 1500<br>LTO-4 800<br>LTO-3 400<br>LTO-2 200<br>LTO-1 100"><i class="search icon"></i> LTO tape capacity (in GB)</div>
							</td>
						</tr>
						<tr>
							<td class="right aligned tt">backupstagingdir</td>
							<td><input type="text" name="backupstagingdir" value="<?=htmlspecialchars($GLOBALS['cfg']['backupstagingdir'] ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['backupstagingdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Path where data will be staged prior to writing to tape</td>
						</tr>
						<tr>
							<td class="right aligned tt">backupdevice</td>
							<td><input type="text" name="backupdevice" value="<?=htmlspecialchars($GLOBALS['cfg']['backupdevice'] ?? '')?>"></td>
							<td></td>
							<td>Tape device through which tar will be used. Usually the default tape device on Linux is <code>/dev/st0</code>.</td>
						</tr>
						<tr>
							<td class="right aligned tt">backupserver</td>
							<td><input type="text" name="backupserver" value="<?=htmlspecialchars($GLOBALS['cfg']['backupserver'] ?? '')?>"></td>
							<td></td>
							<td>Remote tape server, with username. Passwordless ssh is needed if using a remote tape server. example <code>user@tapeserver</code></td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>Data Import/Export</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">enablecsa</td>
							<td><input type="checkbox" name="enablecsa" value="1" <? if (!empty($GLOBALS['cfg']['enablecsa'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Enable reading of Siemens CSA header in DICOM files. This option allows phase encoding direction to be read, but will make archiving SLOW for non-mosaic images.</td>
						</tr>
						<tr>
							<td class="right aligned tt">importchunksize</td>
							<td><input type="number" name="importchunksize" value="<?=htmlspecialchars($GLOBALS['cfg']['importchunksize'] ?? '')?>"></td>
							<td></td>
							<td>Number of files checked by the import module before archiving begins. Default is 5000</td>
						</tr>
						<tr>
							<td class="right aligned tt">numretry</td>
							<td><input type="number" name="numretry" value="<?=htmlspecialchars($GLOBALS['cfg']['numretry'] ?? '')?>"></td>
							<td></td>
							<td>Number of times to retry a failed network operation. Default is 5</td>
						</tr>
						<tr>
							<td class="right aligned tt">enablenfs</td>
							<td><input type="checkbox" name="enablenfs" value="1" <? if (!empty($GLOBALS['cfg']['enablenfs'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Display the NFS export options. Allow NiDB to write to NFS mount points</td>
						</tr>
						<tr>
							<td class="right aligned tt">enableftp</td>
							<td><input type="checkbox" name="enableftp" value="1" <? if (!empty($GLOBALS['cfg']['enableftp'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Display the FTP export options. Uncheck if this site does not have FTP, SCP, or other file transfer services enabled</td>
						</tr>
						<tr>
							<td class="right aligned tt">allowrawdicomexport</td>
							<td><input type="checkbox" name="allowrawdicomexport"  value="1" <? if (!empty($GLOBALS['cfg']['allowrawdicomexport'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Allow DICOM files to be downloaded from this server without being anonymized first. Unchecking this option removes the Download and 3D viewier icons on the study page</td>
						</tr>
						<tr>
							<td class="right aligned tt">redcapurl</td>
							<td><input type="text" name="redcapurl" value="<?=htmlspecialchars($GLOBALS['cfg']['redcapurl'] ?? '')?>"></td>
							<td></td>
							<td>URL of the RedCap Database API to pull data from RedCap into NiDB</td>
						</tr>
						<tr>
							<td class="right aligned tt">redcaptoken</td>
							<td><input type="text" name="redcaptoken" value="<?=htmlspecialchars($GLOBALS['cfg']['redcaptoken'] ?? '')?>"></td>
							<td></td>
							<td>Token required to access RedCap</td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>Quality Control</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">fsldir</td>
							<td><input type="text" name="fsldir" value="<?=htmlspecialchars($GLOBALS['cfg']['fsldir'] ?? '')?>"></td>
							<td></td>
							<td>The value of the FSL_DIR environment variable. Example /opt/fsl/bin</td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>Cluster</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">usecluster</td>
							<td><input type="checkbox" name="usecluster" value="1" <? if (!empty($GLOBALS['cfg']['usecluster'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Use a cluster to perform QC</td>
						</tr>
						<tr>
							<td class="right aligned tt">queuename</td>
							<td><input type="text" name="queuename" value="<?=htmlspecialchars($GLOBALS['cfg']['queuename'] ?? '')?>"></td>
							<td></td>
							<td>Cluster queue name</td>
						</tr>
						<tr>
							<td class="right aligned tt">queueuser</td>
							<td><input type="text" name="queueuser" value="<?=htmlspecialchars($GLOBALS['cfg']['queueuser'] ?? '')?>"></td>
							<td></td>
							<td>Linux username under which the QC cluster jobs are submitted</td>
						</tr>
						<tr>
							<td class="right aligned tt">clustersubmithost</td>
							<td><input type="text" name="clustersubmithost" value="<?=htmlspecialchars($GLOBALS['cfg']['clustersubmithost'] ?? '')?>"></td>
							<td></td>
							<td>Hostname which QC jobs are submitted</td>
						</tr>
						<tr>
							<td class="right aligned tt">clustersubmituser</td>
							<td><input type="text" name="clustersubmituser" value="<?=htmlspecialchars($GLOBALS['cfg']['clustersubmituser'] ?? '')?>"></td>
							<td></td>
							<td>Username to ssh into <code>clustersubmithost</code></td>
						</tr>
						<tr>
							<td class="right aligned tt">qsubpath</td>
							<td><input type="text" name="qsubpath" value="<?=htmlspecialchars($GLOBALS['cfg']['qsubpath'] ?? '')?>"></td>
							<td></td>
							<td>Path to the <code>qsub</code> program. Use a full path to the executable, or just <code>qsub</code> if its already in the PATH environment tt</td>
						</tr>
						<tr>
							<td class="right aligned tt">clusteruser</td>
							<td><input type="text" name="clusteruser" value="<?=htmlspecialchars($GLOBALS['cfg']['clusteruser'] ?? '')?>"></td>
							<td></td>
							<td>Username under which jobs will be submitted to the cluster for the pipeline system</td>
						</tr>
						<tr>
							<td class="right aligned tt">clusternidbpath</td>
							<td><input type="text" name="clusternidbpath" value="<?=htmlspecialchars($GLOBALS['cfg']['clusternidbpath'] ?? '')?>"></td>
							<td></td>
							<td>Path to the directory containing the <i>nidb</i> executable (relative to the cluster itself) on the cluster</td>
						</tr>
						<tr>
							<td class="right aligned tt">qcpath</td>
							<td><input type="text" name="qcpath" value="<?=htmlspecialchars($GLOBALS['cfg']['qcpath'] ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['qcpath'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Path to be used for QC module processing, as seen by NiDB</td>
						</tr>
						<tr>
							<td class="right aligned tt">clusterqcpath</td>
							<td><input type="text" name="clusterqcpath" value="<?=htmlspecialchars($GLOBALS['cfg']['clusterqcpath'] ?? '')?>"></td>
							<td></td>
							<td>Path to be used for QC module processing, as seen by the cluster</td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>CAS Authentication</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">enablecas</td>
							<td><input type="checkbox" name="enablecas" value="1" <? if (!empty($GLOBALS['cfg']['enablecas'])) { echo "checked"; } ?>></td>
							<td></td>
							<td>Use CAS authentication</td>
						</tr>
						<tr>
							<td class="right aligned tt">casserver</td>
							<td><input type="text" name="casserver" value="<?=htmlspecialchars($GLOBALS['cfg']['casserver'] ?? '')?>"></td>
							<td></td>
							<td>CAS server</td>
						</tr>
						<tr>
							<td class="right aligned tt">casport</td>
							<td><input type="number" name="casport" value="<?=htmlspecialchars($GLOBALS['cfg']['casport'] ?? '')?>"></td>
							<td></td>
							<td>CAS port, usually 443</td>
						</tr>
						<tr>
							<td class="right aligned tt">cascontext</td>
							<td><input type="text" name="cascontext" value="<?=htmlspecialchars($GLOBALS['cfg']['cascontext'] ?? '')?>"></td>
							<td></td>
							<td>CAS context</td>
						</tr>
						
						<tr>
							<td colspan="4" class="active"><h3>FTP</h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">localftphostname</td>
							<td><input type="text" name="localftphostname" value="<?=htmlspecialchars($GLOBALS['cfg']['localftphostname'] ?? '')?>"></td>
							<td></td>
							<td>If you allow data to be sent to the local FTP and have configured the FTP site, this will be the information displayed to users on how to access the FTP site.</td>
						</tr>
						<tr>
							<td class="right aligned tt">localftpusername</td>
							<td><input type="text" name="localftpusername" value="<?=htmlspecialchars($GLOBALS['cfg']['localftpusername'] ?? '')?>"></td>
							<td></td>
							<td>Username for the local access FTP account</td>
						</tr>
						<tr>
							<td class="right aligned tt">localftppassword</td>
							<td><input type="text" name="localftppassword" value="<?=htmlspecialchars($GLOBALS['cfg']['localftppassword'] ?? '')?>"></td>
							<td></td>
							<td>Password for local access FTP account. This is displayed to the users in clear text.</td>
						</tr>

						<tr>
							<td colspan="4" class="active"><h3>NiDB Directories<br><span class="tiny">Leave off trailing slashes</span></h3></td>
						</tr>
						<tr>
							<td class="right aligned tt"><b>nidbdir</b></td>
							<td><input type="text" name="nidbdir" value="<?=htmlspecialchars($nidbdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['nidbdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td><b>Main NiDB installation directory</b></td>
						</tr>
						<tr>
							<td class="right aligned tt"><b>webdir</b></td>
							<td><input type="text" name="webdir" value="<?=htmlspecialchars($webdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['webdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td><b>Root of the website directory (Frontend)</b></td>
						</tr>
						<tr>
							<td class="right aligned tt">lockdir</td>
							<td><input type="text" name="lockdir" value="<?=htmlspecialchars($lockdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['lockdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Lock directory for the programs</td>
						</tr>
						<tr>
							<td class="right aligned tt">logdir</td>
							<td><input type="text" name="logdir" value="<?=htmlspecialchars($logdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['logdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Log directory for the programs</td>
						</tr>
						<tr>
							<td class="right aligned tt">mountdir</td>
							<td><input type="text" name="mountdir" value="<?=htmlspecialchars($mountdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['mountdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Directory in which user data directories are mounted and any directories which should be accessible from the NFS mount export option of the Search page. For example, if the user enters <code>/home/user1/data/testing</code> the mountdir will be prepended to point to the real mount point of <code>/mount/home/user1/data/testing</code>. This prevents users from writing data to the OS directories.</td>
						</tr>
						<tr>
							<td class="right aligned tt">qcmoduledir</td>
							<td><input type="text" name="qcmoduledir" value="<?=htmlspecialchars($qcmoduledir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['qcmoduledir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Directory containing QC modules. Usually a subdirectory of the programs directory</td>
						</tr>


						<tr>
							<td colspan="4" class="active"><h3>Data Directories<br><span class="tiny">Leave off trailing slashes</span></h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">archivedir</td>
							<td><input type="text" name="archivedir" value="<?=htmlspecialchars($archivedir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['archivedir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Directory for archived data. All binary data is stored in this directory.</td>
						</tr>
						<? for ($t = 1; $t <= 4; $t++) { $tierdir = ${"archivedir$t"}; ?>
						<tr>
							<td class="right aligned tt">archivedir<?=$t?></td>
							<td><input type="text" name="archivedir<?=$t?>" value="<?=htmlspecialchars($tierdir ?? '')?>"></td>
							<td class="center aligned"><? if ($tierdir == "") { ?><i class="large grey minus icon"></i><? } elseif (file_exists($tierdir)) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Optional storage tier <?=$t?>. Reserved for tiered storage; leave blank if unused.</td>
						</tr>
						<? } ?>
						<tr>
							<td class="right aligned tt">backupdir</td>
							<td><input type="text" name="backupdir" value="<?=htmlspecialchars($backupdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['backupdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>All data is copied to this directory at the same time it is added to the archive directory. This can be useful if you want to use a tape backup and only copy out newer files from this directory to fill up a tape.</td>
						</tr>
						<tr>
							<td class="right aligned tt">exportdir</td>
							<td><input type="text" name="exportdir" value="<?=htmlspecialchars($exportdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['exportdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Temporary exports: web downloads (DICOM, NIfTI, BIDS, squirrel) and local FTP exports. This directory is cleaned periodically by cron, so files here are not permanent. It must <b>not</b> be inside the [webdir]: web downloads are served only through <code>exportdownload.php</code>.</td>
						</tr>
						<tr>
							<td class="right aligned tt">importdir</td>
							<td><input type="text" name="importdir" value="<?=htmlspecialchars($importdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['importdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Old method of importing data. Unused</td>
						</tr>
						<tr>
							<td class="right aligned tt">incomingdir</td>
							<td><input type="text" name="incomingdir" value="<?=htmlspecialchars($incomingdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['incomingdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>All data received from the DICOM receiver is placed in the root of this directory. All non-DICOM data is stored in numbered sub-directories of this directory.</td>
						</tr>
						<tr>
							<td class="right aligned tt">packageimportdir</td>
							<td><input type="text" name="packageimportdir" value="<?=htmlspecialchars($packageimportdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['packageimportdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>If using the data package export/import feature, packages to be imported should be placed here</td>
						</tr>
						<tr>
							<td class="right aligned tt">problemdir</td>
							<td><input type="text" name="problemdir" value="<?=htmlspecialchars($problemdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['problemdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Files which encounter problems during import/archiving are placed here</td>
						</tr>
						<tr>
							<td class="right aligned tt">downloaddir</td>
							<td><input type="text" name="downloaddir" value="<?=htmlspecialchars($downloaddir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['downloaddir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>
								Permanent downloads: package exports, NDA exports, public downloads, and public datasets. This directory is not cleaned by cron. It must <b>not</b> be inside the [webdir]: files here are served only through NiDB pages that check permissions. Downloads can be very large, so put this on a filesystem with enough space.
							</td>
						</tr>
						<tr>
							<td class="right aligned tt">uploaddir</td>
							<td><input type="text" name="uploaddir" value="<?=htmlspecialchars($uploaddir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['uploaddir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Uploaded data is placed here</td>
						</tr>
						<tr>
							<td class="right aligned tt">uploadeddir</td>
							<td><input type="text" name="uploadeddir" value="<?=htmlspecialchars($uploadeddir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['uploadeddir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Data received from the api.php and import pages is placed here</td>
						</tr>
						<tr>
							<td class="right aligned tt">uploadstagingdir</td>
							<td><input type="text" name="uploadstagingdir" value="<?=htmlspecialchars($uploadstagingdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['uploadstagingdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Data being imported into NiDB is copied here for staging and preparation for archiving. Files are unzipped, parsed, and cataloged prior to import into NiDB so that the user can view the upload contents.</td>
						</tr>
						<tr>
							<td class="right aligned tt">tmpdir</td>
							<td><input type="text" name="tmpdir" value="<?=htmlspecialchars($tmpdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['tmpdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Directory used for temporary operations. Depending upon data sizes requested or processed, this directory may get very large, and may need to be outside of the OS drive.</td>
						</tr>
						<tr>
							<td class="right aligned tt">deleteddir</td>
							<td><input type="text" name="deleteddir" value="<?=htmlspecialchars($deleteddir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['deleteddir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Data is not usually deleted. It may be removed from the database and not appear on the website, but the data will end up in this directory.</td>
						</tr>


						<tr>
							<td colspan="4" class="active"><h3>Cluster/pipeline Directories<br><span class="tiny">Leave off trailing slashes</span></h3></td>
						</tr>
						<tr>
							<td class="right aligned tt">analysisdir</td>
							<td><input type="text" name="analysisdir" value="<?=htmlspecialchars($analysisdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['analysisdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Pipeline analysis directory (full path, including any /mount prefixes specified in [mountdir]) for data stored in the <code>/S1234ABC/<b>PipelineName</b>/1</code> format</td>
						</tr>
						<tr>
							<td class="right aligned tt">analysisdirb</td>
							<td><input type="text" name="analysisdirb" value="<?=htmlspecialchars($analysisdirb ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['analysisdirb'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Pipeline analysis directory (full path, including any /mount prefixes specified in [mountdir]) for data stored in the <code>/<b>PipelineName</b>/S1234ABC/1</code> format</td>
						</tr>
						<tr>
							<td class="right aligned tt">clusteranalysisdir</td>
							<td><input type="text" name="clusteranalysisdir" value="<?=htmlspecialchars($clusteranalysisdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['clusteranalysisdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Pipeline analysis directory as seen from the cluster (full path, including any /mount prefixes specified in [mountdir]) for data stored in the <code>/S1234ABC/<b>PipelineName</b>/1</code> format</td>
						</tr>
						<tr>
							<td class="right aligned tt">clusteranalysisdirb</td>
							<td><input type="text" name="clusteranalysisdirb" value="<?=htmlspecialchars($clusteranalysisdirb ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['clusteranalysisdirb'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Pipeline analysis directory as seen from the cluster (full path, including any /mount prefixes specified in [mountdir]) for data stored in the <code>/<b>PipelineName</b>/S1234ABC/1</code> format</td>
						</tr>
						<tr>
							<td class="right aligned tt">groupanalysisdir</td>
							<td><input type="text" name="groupanalysisdir" value="<?=htmlspecialchars($groupanalysisdir ?? '')?>"></td>
							<td class="center aligned"><? if (file_exists($GLOBALS['cfg']['groupanalysisdir'] ?? '')) { ?><i class="large green check circle icon"></i><? } else { ?><i class="large red exclamation circle icon"></i><? } ?></td>
							<td>Pipeline directory for group analyses (full path, including any /mount prefixes specified in [mountdir])</td>
						</tr>
					</table>
					
					<? if ($returnpage == "settings") { ?>
					<div class="ui bottom attached center aligned segment">
						<div class="ui huge primary button" onClick="document.configform.submit();">Save Settings</div>
					</div>
					<? } ?>
					</form>
					<!-- standalone form for the 'Send test email' button (forms cannot be nested inside configform) -->
					<form id="testemailform" method="post" action="settings.php">
						<?=CSRFTokenField()?>
						<input type="hidden" name="action" value="testemail">
					</form>
			</div>

			<div class="ui bottom attached tab segment" data-tab="phpvars">
					<table class="ui very compact collapsing celled table">
						<thead>
							<tr>
								<th>PHP variable</th>
								<th>Current value</th>
							</tr>
						</thead>
						<tr>
							<td>max_input_vars</td>
							<td><?=get_cfg_var('max_input_vars')?></td>
						</tr>
						<tr>
							<td>post_max_size</td>
							<td><?=get_cfg_var('post_max_size')?></td>
						</tr>
						<tr>
							<td>upload_max_filesize</td>
							<td><?=get_cfg_var('upload_max_filesize')?></td>
						</tr>
						<tr>
							<td>max_file_uploads</td>
							<td><?=get_cfg_var('max_file_uploads')?></td>
						</tr>
					</table>
			</div>

			<div class="ui bottom attached tab segment" data-tab="cron">
					Crontab for <?=system("whoami"); ?><br>
					<pre><?=system("crontab -l"); ?></pre>
			</div>

			<? foreach ($extratabs as $tabid => $tab) { ?>
			<div class="ui bottom attached tab segment" data-tab="<?=htmlspecialchars($tabid)?>">
				<? call_user_func($tab['render']); ?>
			</div>
			<? } ?>
		</div>
		<script>
			$(document).ready(function() {
				/* keep the selected tab in the URL hash so a reload (or a PRG redirect to settings.php#tab) returns to it */
				$('#settingstabs .item').tab({
					onVisible: function(tab) { history.replaceState(null, '', '#' + tab); }
				});
				var hash = window.location.hash.substring(1);
				if (hash && $('#settingstabs .item[data-tab="' + hash.replace(/[^a-z0-9_-]/gi, '') + '"]').length) {
					$('#settingstabs .item').tab('change tab', hash);
				}
			});
		</script>
		<?
	}


	/* -------------------------------------------- */
	/* ------- WriteConfig ------------------------ */
	/* -------------------------------------------- */
	function WriteConfig($c) {
		
		?>
		<br><br>
		<div class="ui message">
		<?
		
		$enablebackup = 0;
		
		/* escape all the variables and put them back into meaningful variable names */
		foreach ($c as $key => $value) {
			if (is_scalar($value)) {
				$$key = trim($c[$key]);
			}
			else {
				$$key = $c[$key];
			}
		}
		
		/* self-signup is off unless explicitly on. The domain list may only hold domain characters, commas
		   and spaces, so it can't break the config file's one-line format */
		$allowselfsignup = ((($allowselfsignup ?? '') == '1') ? '1' : '0');
		$allowselfsignupdomains = strtolower(trim(preg_replace('/[^A-Za-z0-9., -]/', '', (string)($allowselfsignupdomains ?? ''))));

		/* fill in missing values with defaults */
		if ($modulefileiothreads == "") { $modulefileiothreads = 1; }
		if ($moduleexportthreads == "") { $moduleexportthreads = 2; }
		if ($moduleexportnonimagingthreads == "") { $moduleexportnonimagingthreads = 2; }
		if ($moduleimportthreads == "") { $moduleimportthreads = 1; }
		if ($modulemriqathreads == "") { $modulemriqathreads = 4; }
		if ($modulepipelinethreads == "") { $modulepipelinethreads = 4; }
		if ($moduleimportuploadedthreads == "") { $moduleimportuploadedthreads = 1; }
		if ($moduleqcthreads == "") { $moduleqcthreads = 2; }
		if ($moduleuploadthreads == "") { $moduleuploadthreads = 1; }
		if ($modulebackupthreads == "") { $modulebackupthreads = 1; }
		if ($moduleauditthreads == "") { $moduleauditthreads = 1; }
		if ($moduleminipipelinethreads == "") { $moduleminipipelinethreads = 4; }
		if ($modulemaintenancethreads == "") { $modulemaintenancethreads = 1; }
		
		if ($analysisdir == "") { $analysisdir = "/nidb/data/pipeline"; }
		if ($analysisdirb == "") { $analysisdirb = "/nidb/data/pipelineb"; }
		if ($archivedir == "") { $archivedir = "/nidb/data/archive"; }
		/* storage tiers (archivedir1..archivedir4): optional, blank by default. Reserved for tiered storage. */
		if (!isset($archivedir1)) { $archivedir1 = ""; }
		if (!isset($archivedir2)) { $archivedir2 = ""; }
		if (!isset($archivedir3)) { $archivedir3 = ""; }
		if (!isset($archivedir4)) { $archivedir4 = ""; }
		if ($backupdir == "") { $backupdir = "/nidb/data/backup"; }
		if ($clusteranalysisdir == "") { $clusteranalysisdir = "/nidb/data/pipeline"; }
		if ($clusteranalysisdirb == "") { $clusteranalysisdirb = "/nidb/data/pipelineb"; }
		if ($deleteddir == "") { $deleteddir = "/nidb/data/deleted"; }
		if ($downloaddir == "") { $downloaddir = "/nidb/data/download"; }
		if ($exportdir == "") { $exportdir = "/nidb/data/ftp"; }
		if ($groupanalysisdir == "") { $groupanalysisdir = "/nidb/data/pipelinegroup"; }
		if ($importdir == "") { $importdir = "/nidb/data/import"; }
		if ($incomingdir == "") { $incomingdir = "/nidb/data/dicomincoming"; }
		if ($lockdir == "") { $lockdir = "/nidb/lock"; }
		if ($logdir == "") { $logdir = "/nidb/logs"; }
		if ($mountdir == "") { $mountdir = "/mount"; }
		if ($nidbdir == "") { $nidbdir = "/nidb"; }
		if ($packageimportdir == "") { $packageimportdir = "/nidb/data/packageimport"; }
		if ($problemdir == "") { $problemdir = "/nidb/data/problem"; }
		if ($qcmoduledir == "") { $qcmoduledir = "/nidb/qcmodules"; }
		if ($tmpdir == "") { $tmpdir = "/nidb/data/tmp"; }
		if ($uploaddir == "") { $uploaddir = "/nidb/data/upload"; }
		if ($uploadeddir == "") { $uploadeddir = "/nidb/data/uploaded"; }
		if ($uploadstagingdir == "") { $uploadstagingdir = "/nidb/data/uploadstaging"; }
		if ($webdir == "") { $webdir = "/var/www/html"; }
		
		
		$year = date("Y");
		
		$str = "# NiDB configuration file
# ------------------------------------------------------------------------------
# NIDB nidb.cfg
# Copyright (C) 2004-$year
# Gregory A Book (gregory.book@hhchealth.org) (gregory.a.book@gmail.com)
# Olin Neuropsychiatry Research Center, Hartford Hospital
# ------------------------------------------------------------------------------
# GPLv3 License:
#
# This program is free software: you can redistribute it and/or modify
# it under the terms of the GNU General Public License as published by
# the Free Software Foundation, either version 3 of the License, or
# (at your option) any later version.
#
# This program is distributed in the hope that it will be useful,
# but WITHOUT ANY WARRANTY; without even the implied warranty of
# MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
# GNU General Public License for more details.
#
# You should have received a copy of the GNU General Public License
# along with this program.  If not, see http://www.gnu.org/licenses/.
# ------------------------------------------------------------------------------

# ----- System availability -----
[offline] = 0

# ----- Debug -----
[debug] = $debug
[hideerrors] = $hideerrors

# ----- Database -----
[mysqlhost] = $mysqlhost
[mysqluser] = $mysqluser
[mysqlpassword] = $mysqlpassword
[mysqldatabase] = $mysqldatabase
[mysqlclusteruser] = $mysqlclusteruser
[mysqlclusterpassword] = $mysqlclusterpassword

# ----- modules -----
[moduleauditthreads] = $moduleauditthreads
[modulebackupthreads] = $modulebackupthreads
[moduleexportnonimagingthreads] = $moduleexportnonimagingthreads
[moduleexportthreads] = $moduleexportthreads
[modulefileiothreads] = $modulefileiothreads
[moduleimportthreads] = $moduleimportthreads
[moduleimportuploadedthreads] = $moduleimportuploadedthreads
[modulemaintenancethreads] = $modulemaintenancethreads
[moduleminipipelinethreads] = $moduleminipipelinethreads
[modulemriqathreads] = $modulemriqathreads
[modulepipelinethreads] = $modulepipelinethreads
[moduleqcthreads] = $moduleqcthreads
[moduleuploadthreads] = $moduleuploadthreads

# ----- E-mail -----
[emailusername] = $emailusername
[emailpassword] = $emailpassword
[emailserver] = $emailserver
[emailport] = $emailport
[emailfrom] = $emailfrom
[adminemail] = $adminemail
[emailonerror] = $emailonerror

# ----- Site/server options -----
[siteurl] = $siteurl
[version] = $version
[sitename] = $sitename
[sitecolor] = $sitecolor
[ispublic] = $ispublic
[sitetype] = $sitetype
[uploadsizelimit] = $uploadsizelimit
[displayrecentstudies] = $displayrecentstudies
[displayrecentstudydays] = $displayrecentstudydays

# ----- features -----
[enablebackup] = $enablebackup
[enablecalendar] = $enablecalendar
[enabledatamenu] = $enabledatamenu
[enablepipelines] = $enablepipelines
[enablepublicdownloads] = $enablepublicdownloads
[enablerdoc] = $enablerdoc
[enableremoteconn] = $enableremoteconn
[enablewebexport] = $enablewebexport

# ----- security options -----
[setupips] = $setupips
[allowselfsignup] = $allowselfsignup
[allowselfsignupdomains] = $allowselfsignupdomains

# ----- backup options -----
[backupsize] = $backupsize
[backupstagingdir] = $backupstagingdir
[backupdevice] = $backupdevice
[backupserver] = $backupserver

# ----- import/export options -----
[enablecsa] = $enablecsa
[importchunksize] = $importchunksize
[numretry] = $numretry
[enablenfs] = $enablenfs
[enableftp] = $enableftp
[allowrawdicomexport] = $allowrawdicomexport

# ----- qc -----
[fsldir] = $fsldir

# ----- cluster -----
[usecluster] = $usecluster
[queuename] = $queuename
[queueuser] = $queueuser
[clustersubmithost] = $clustersubmithost
[clustersubmituser] = $clustersubmituser
[qsubpath] = $qsubpath
[clusteruser] = $clusteruser
[clusternidbpath] = $clusternidbpath
[qcpath] = $qcpath
[clusterqcpath] = $clusterqcpath

# ----- CAS authentication -----
[enablecas] = $enablecas
[casserver] = $casserver
[casport] = $casport
[cascontext] = $cascontext

# ----- local FTP info -----
[localftphostname] = $localftphostname
[localftpusername] = $localftpusername
[localftppassword] = $localftppassword

# ----- Directories (alphabetical list) -----
[analysisdir] = $analysisdir
[analysisdirb] = $analysisdirb
[archivedir] = $archivedir
[archivedir1] = $archivedir1
[archivedir2] = $archivedir2
[archivedir3] = $archivedir3
[archivedir4] = $archivedir4
[backupdir] = $backupdir
[clusteranalysisdir] = $clusteranalysisdir
[clusteranalysisdirb] = $clusteranalysisdirb
[deleteddir] = $deleteddir
[downloaddir] = $downloaddir
[exportdir] = $exportdir
[groupanalysisdir] = $groupanalysisdir
[importdir] = $importdir
[incomingdir] = $incomingdir
[lockdir] = $lockdir
[logdir] = $logdir
[mountdir] = $mountdir
[nidbdir] = $nidbdir
[packageimportdir] = $packageimportdir
[problemdir] = $problemdir
[qcmoduledir] = $qcmoduledir
[tmpdir] = $tmpdir
[uploaddir] = $uploaddir
[uploadeddir] = $uploadeddir
[uploadstagingdir] = $uploadstagingdir
[webdir] = $webdir
";

		if (($GLOBALS['cfg']['cfgpath'] == null) || ($GLOBALS['cfg']['cfgpath'] == "")) {
			$GLOBALS['cfg']['cfgpath'] = "/nidb/nidb.cfg";
		}
		
		$ret = file_put_contents($GLOBALS['cfg']['cfgpath'], $str);
		if (($ret === false) || ($ret === null) || ($ret == 0)) {
			?><div class="staticmessage">Problem writing [<?=$GLOBALS['cfg']['cfgpath']?>]. Is the file writeable to the [<?=system("whoami"); ?>] account?</div><?
		}
		else {
			?>Config file has been written to <code><?=$GLOBALS['cfg']['cfgpath']?></code><br><?
		}

		?></div><?
	}


	/* -------------------------------------------- */
	/* ------- GetModuleLockFiles ----------------- */
	/* -------------------------------------------- */
	/* lock files are named <modulename>.<pid> (see nidb::ModuleCreateLockFile) */
	function GetModuleLockFiles($modulename) {
		$files = glob($GLOBALS['cfg']['lockdir'] . "/" . $modulename . ".*");
		if (!is_array($files)) { $files = array(); }
		return $files;
	}


	/* -------------------------------------------- */
	/* ------- GetDicomIncomingFiles -------------- */
	/* -------------------------------------------- */
	/* Returns the files in the incoming directory (and its import sub-directories) that are waiting
	   to be parsed by the import module, as array(path => SplFileInfo). The import module does not
	   log these to dicom_monitor, so the directory is the source of truth. Skips partial transfers
	   (.part) and files that are already Parsed (still on disk while their series is archived). */
	function GetDicomIncomingFiles() {
		$files = array();
		$dir = rtrim($GLOBALS['cfg']['incomingdir'] ?? '', '/'); /* no trailing slash, so paths match the import module's */
		if (($dir == '') || !is_dir($dir))
			return $files;

		try {
			$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
			foreach ($it as $path => $fileinfo) {
				if ($fileinfo->isFile() && (strtolower(substr($path, -5)) != '.part'))
					$files[$path] = $fileinfo;
			}
		}
		catch (Exception $e) {
			/* a sub-directory removed by the import module mid-scan; count what was found */
		}

		$sqlstring = "select file_path from dicom_monitor where file_status = 'Parsed'";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC))
			unset($files[$row['file_path']]);

		return $files;
	}


	/* -------------------------------------------- */
	/* ------- DicomReceiverCounts ---------------- */
	/* -------------------------------------------- */
	/* Counts for the DICOM receiver monitor (dicomimport.php), used by both the initial page render
	   and the ajax refresh. Received is counted from disk (see GetDicomIncomingFiles); Parsed and
	   Error come from dicom_monitor. */
	function DicomReceiverCounts() {
		$counts = array('Received' => count(GetDicomIncomingFiles()), 'Parsed' => 0, 'Error' => 0);
		$sqlstring = "select file_status, count(*) 'count' from dicom_monitor where file_status in ('Parsed', 'Error') group by file_status";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			if (isset($counts[$row['file_status']]))
				$counts[$row['file_status']] = (int)$row['count'];
		}
		return array(
			'received' => $counts['Received'],
			'parsed'   => $counts['Parsed'],
			'error'    => $counts['Error'],
			'total'    => $counts['Received'] + $counts['Parsed'] + $counts['Error']
		);
	}


	/* -------------------------------------------- */
	/* ------- DicomReceiverServiceStatus --------- */
	/* -------------------------------------------- */
	/* Returns the status of the import module and the dcmrcv service for the DICOM receiver
	   monitor (dicomimport.php), used by both the initial page render and the ajax refresh.
	   Each entry is array('status' => running|stopped/idle/locked|disabled, 'desc' => mouseover text). */
	function DicomReceiverServiceStatus() {

		/* ----- import module (same fields as adminmodules.php) ----- */
		$importstatus = "disabled";
		$sqlstring = "select module_status, module_isactive from modules where module_name = 'import'";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		if ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			if (!$row['module_isactive'])
				$importstatus = "disabled";
			elseif ($row['module_status'] == "running")
				$importstatus = "running";
			elseif (count(GetModuleLockFiles("import")) > 0)
				$importstatus = "locked"; /* idle, but a leftover lock file will stop it from starting */
			else
				$importstatus = "idle";
		}
		$importdesc = array(
			'running'  => "The import module is currently archiving received DICOM files",
			'idle'  => "The import module is idle. This is normal; it starts periodically to archive received DICOM files",
			'locked'   => "The import module is idle, but a lock file exists. The import module will not run until the lock file is deleted (Admin > Modules > reset)",
			'disabled' => "The import module is disabled (Admin > Modules). Received DICOM files will not be archived"
		);

		/* ----- dcmrcv (same process check as status.php) ----- */
		$dcmrcvstatus = "stopped";
		$ps = trim(`ps -ef | grep '/nidb/bin/dcm4che'` ?? '');
		foreach (explode("\n", $ps) as $line) {
			if (contains($line, "java -cp")) {
				$dcmrcvstatus = "running";
				break;
			}
		}
		/* not running and not set to start at boot. is-enabled works for both the systemd unit and
		   the sysv init script; any other output (e.g. no systemctl) is treated as enabled */
		if ($dcmrcvstatus != "running") {
			$enabled = trim(`systemctl is-enabled dcmrcv 2>/dev/null` ?? '');
			if (($enabled == "disabled") || ($enabled == "masked"))
				$dcmrcvstatus = "disabled";
		}
		$dcmrcvdesc = array(
			'running'  => "The DICOM receiver (dcmrcv) is running and accepting DICOM files",
			'stopped'  => "The DICOM receiver (dcmrcv) is not running. DICOM files sent to NiDB will not be received",
			'disabled' => "The DICOM receiver (dcmrcv) service is disabled and not running. DICOM files sent to NiDB will not be received"
		);

		return array(
			'import' => array('status' => $importstatus, 'desc' => $importdesc[$importstatus]),
			'dcmrcv' => array('status' => $dcmrcvstatus, 'desc' => $dcmrcvdesc[$dcmrcvstatus])
		);
	}


	/* -------------------------------------------- */
	/* ------- DicomArchivedSummaryHTML ----------- */
	/* -------------------------------------------- */
	/* Returns the archived-files summary table for the DICOM receiver monitor (dicomimport.php) as
	   an HTML string, so the same markup is used for the page's initial render and for the ajax
	   refresh endpoint. One row per PatientID/StudyDatetime/SeriesNumber. */
	function DicomArchivedSummaryHTML() {
		ob_start();
		$sqlstring = "select PatientID, StudyDatetime, SeriesNumber, min(file_datetime) 'oldestfile', max(file_datetime) 'newestfile', count(*) 'numfiles' from dicom_monitor where file_status = 'Archived' group by PatientID, StudyDatetime, SeriesNumber order by StudyDatetime desc, SeriesNumber asc, PatientID asc";
		$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		if (mysqli_num_rows($result) < 1) {
			?><div class="ui basic segment">No archived files</div><?
		}
		else {
			?>
			<style>
				/* 2px separator on the first row of each study-datetime group. Applied to the cells
				   (not the tr) so it paints in Fomantic's border-collapse: separate model. */
				table.dicomarchived tr.studygroup td { border-top: 2px solid #888 }
			</style>
			<table class="ui small very compact celled grey table dicomarchived">
				<thead>
					<tr>
						<th>PatientID</th>
						<th>Study Datetime</th>
						<th>Series Number</th>
						<th>Oldest file date</th>
						<th>Newest file date</th>
						<th class="right aligned">Files</th>
					</tr>
				</thead>
				<tbody>
				<?
					/* rows are ordered by PatientID, StudyDatetime, SeriesNumber, so a study group is a
					   run of rows sharing the same PatientID + StudyDatetime. Draw a 2px top border on
					   the first row of each new group (except the very first, which already sits under
					   the header) to visually separate one study's series from the next. */
					$prevgroup = null;
					while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
						$group = ($row['PatientID'] ?? '') . '|' . ($row['StudyDatetime'] ?? '');
						$newgroup = ($prevgroup !== null && $group !== $prevgroup);
						$prevgroup = $group;
						$rowclass = $newgroup ? ' class="studygroup"' : '';
						?>
						<tr<?=$rowclass?>>
							<td><?=htmlspecialchars($row['PatientID'] ?? '')?></td>
							<td><?=htmlspecialchars($row['StudyDatetime'] ?? '')?></td>
							<td><?=htmlspecialchars($row['SeriesNumber'] ?? '')?></td>
							<td><?=htmlspecialchars($row['oldestfile'] ?? '')?></td>
							<td><?=htmlspecialchars($row['newestfile'] ?? '')?></td>
							<td class="right aligned"><?=number_format((int)$row['numfiles'])?></td>
						</tr>
						<?
					}
				?>
				</tbody>
			</table>
			<?
		}
		return ob_get_clean();
	}


	/* -------------------------------------------- */
	/* ------- FileIODetails ---------------------- */
	/* -------------------------------------------- */
	/* Human-readable details of what a fileio operation acts on, resolved from the data_id (and,
	   for a merge, the merge id list) to UIDs / pipeline names / study numbers. All ids are cast to
	   int before use. Returns an empty string when there is nothing to show. */
	function FileIODetails($operation, $datatype, $dataid, $mergeid, $mergeids, $modality) {

		/* run a select whose parameters are all ints; returns the result set */
		$q = function($sqlstring, $ids) {
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, str_repeat('i', count($ids)), ...$ids);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, $ids);
			mysqli_stmt_close($stmt);
			return $result;
		};

		/* a merge shows the list of subject UIDs being merged together */
		if ($operation === 'merge') {
			$ids = array();
			if ((int)$mergeid > 0) $ids[] = (int)$mergeid;
			foreach (explode(',', (string)$mergeids) as $mid) {
				$mid = (int)trim($mid);
				if ($mid > 0) $ids[] = $mid;
			}
			$ids = array_values(array_unique($ids));
			if (count($ids) < 1) return '';
			$uids = array();
			$result = $q("select uid from subjects where subject_id in (" . implode(',', array_fill(0, count($ids), '?')) . ") order by uid", $ids);
			while ($r = mysqli_fetch_array($result, MYSQLI_ASSOC)) $uids[] = $r['uid'];
			return implode(', ', $uids);
		}

		$dataid = (int)$dataid;
		if ($dataid < 1) return '';

		if ($datatype === 'subject') {
			$result = $q("select uid from subjects where subject_id = ?", array($dataid));
			if ($r = mysqli_fetch_array($result, MYSQLI_ASSOC)) return $r['uid'];
		}
		elseif ($datatype === 'study') {
			$sqlstring = "select b.uid, a.study_num from studies a left join enrollment c on a.enrollment_id = c.enrollment_id left join subjects b on c.subject_id = b.subject_id where a.study_id = ?";
			$result = $q($sqlstring, array($dataid));
			if ($r = mysqli_fetch_array($result, MYSQLI_ASSOC)) return $r['uid'] . $r['study_num'];
		}
		elseif ($datatype === 'series') {
			/* series live in per-modality tables, so the modality selects the table/id column.
			   Validate against the tables that actually exist (cached once) so an unexpected
			   modality can't reference a missing table and fatal the page. */
			static $seriestables = null;
			if ($seriestables === null) {
				$seriestables = array();
				$sqlstring = "select table_name from information_schema.tables where table_schema = database() and table_name like '%\\_series'";
				$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
				while ($r = mysqli_fetch_array($result, MYSQLI_ASSOC))
					$seriestables[strtolower($r['table_name'])] = true;
			}
			$mod = strtolower(preg_replace('/[^A-Za-z]/', '', (string)$modality));
			if ($mod === '') return '';
			$tbl = $mod . '_series';
			$idcol = $mod . 'series_id';
			if (!isset($seriestables[$tbl])) return '';
			$sqlstring = "select d.uid, b.study_num, a.series_num from $tbl a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.$idcol = ?";
			$result = $q($sqlstring, array($dataid));
			if ($r = mysqli_fetch_array($result, MYSQLI_ASSOC)) return $r['uid'] . $r['study_num'] . '-' . $r['series_num'];
		}
		elseif ($datatype === 'analysis') {
			$sqlstring = "select p.pipeline_name, s.uid, st.study_num from analysis a left join pipelines p on a.pipeline_id = p.pipeline_id left join studies st on a.study_id = st.study_id left join enrollment e on st.enrollment_id = e.enrollment_id left join subjects s on e.subject_id = s.subject_id where a.analysis_id = ?";
			$result = $q($sqlstring, array($dataid));
			if ($r = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
				$parts = array();
				if (trim((string)$r['pipeline_name']) !== '') $parts[] = $r['pipeline_name'];
				if (trim((string)$r['uid']) !== '') $parts[] = $r['uid'] . $r['study_num'];
				return implode(' · ', $parts);
			}
		}
		elseif ($datatype === 'pipeline') {
			$result = $q("select pipeline_name from pipelines where pipeline_id = ?", array($dataid));
			if ($r = mysqli_fetch_array($result, MYSQLI_ASSOC)) return $r['pipeline_name'];
		}

		return '';
	}


	/* -------------------------------------------- */
	/* ------- GetFileIORequests ------------------ */
	/* -------------------------------------------- */
	/* Builds the fileio_requests list for filesio.php - both the initial page render and the ajax
	   refresh endpoint - so both use identical data and the same per-user access filtering (a
	   non-site-admin only sees their own requests). Returns array($rows, $pendingCount). */
	function GetFileIORequests() {
		if ($GLOBALS['issiteadmin']) {
			$sqlstring = "SELECT `fileiorequest_id`, `fileio_operation`, `data_type`, `data_id`, `modality`, `merge_id`, `merge_ids`, `request_status`, `request_message`, `username`, `requestdate`, `startdate`, `enddate` FROM `fileio_requests` order by fileiorequest_id desc limit 1000";
			$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
		}
		else {
			$sqlstring = "SELECT `fileiorequest_id`, `fileio_operation`, `data_type`, `data_id`, `modality`, `merge_id`, `merge_ids`, `request_status`, `request_message`, `username`, `requestdate`, `startdate`, `enddate` FROM `fileio_requests` where username = ? order by fileiorequest_id desc limit 1000";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 's', $GLOBALS['username']);
			$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, array($GLOBALS['username']));
		}

		$rows = array();
		$pendingCount = 0;
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			if ($row['request_status'] === 'pending') $pendingCount++;
			$enddate = ($row['enddate'] === '0000-00-00 00:00:00' || $row['enddate'] === '') ? '' : $row['enddate'];

			$duration = '';
			$validStart = ($row['startdate'] !== '0000-00-00 00:00:00' && $row['startdate'] !== '');
			$validEnd   = ($row['enddate']   !== '0000-00-00 00:00:00' && $row['enddate']   !== '');
			if ($validStart && $validEnd) {
				$diff = strtotime($row['enddate']) - strtotime($row['startdate']);
				if ($diff > 0) {
					$h = (int)floor($diff / 3600);
					$m = (int)floor(($diff % 3600) / 60);
					$s = (int)($diff % 60);
					if ($h > 0)      $duration = "{$h}h {$m}m {$s}s";
					elseif ($m > 0)  $duration = "{$m}m {$s}s";
					else             $duration = "{$s}s";
				}
			}

			$rows[] = array(
				'fileiorequest_id' => (int)$row['fileiorequest_id'],
				'username'         => $row['username'],
				'requestdate'      => $row['requestdate'],
				'fileio_operation' => $row['fileio_operation'],
				'operation'        => ucfirst($row['fileio_operation']) . ' ' . $row['data_type'],
				'details'          => FileIODetails($row['fileio_operation'], $row['data_type'], $row['data_id'], $row['merge_id'], $row['merge_ids'], $row['modality']),
				'request_status'   => $row['request_status'],
				'request_message'  => $row['request_message'],
				'enddate'          => $enddate,
				'duration'         => $duration,
			);
		}
		return array($rows, $pendingCount);
	}


	/* -------------------------------------------- */
	/* ------- GetUserFavorites ------------------- */
	/* -------------------------------------------- */
	/* returns the object IDs (as array keys) the current user has favorited, for an object type ('pipeline' or 'group') */
	function GetUserFavorites($objecttype) {
		$favorites = array();
		$userid = (int)($GLOBALS['userid'] ?? 0);
		if ($userid < 1) { return $favorites; }

		$sqlstring = "select object_id from favorites where user_id = ? and object_type = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'is', $userid, $objecttype);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userid, $objecttype]);
		while ($row = mysqli_fetch_array($result, MYSQLI_ASSOC)) {
			$favorites[(int)$row['object_id']] = true;
		}
		mysqli_stmt_close($stmt);

		return $favorites;
	}


	/* -------------------------------------------- */
	/* ------- IsUserFavorite --------------------- */
	/* -------------------------------------------- */
	/* returns true if the current user has favorited the object */
	function IsUserFavorite($objecttype, $objectid) {
		$userid = (int)($GLOBALS['userid'] ?? 0);
		$objectid = (int)$objectid;
		if ($userid < 1) { return false; }

		$sqlstring = "select favorite_id from favorites where user_id = ? and object_type = ? and object_id = ? limit 1";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'isi', $userid, $objecttype, $objectid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userid, $objecttype, $objectid]);
		$isfavorite = (mysqli_num_rows($result) > 0);
		mysqli_stmt_close($stmt);

		return $isfavorite;
	}


	/* -------------------------------------------- */
	/* ------- SetUserFavorite -------------------- */
	/* -------------------------------------------- */
	/* add or remove an object from the current user's favorites. The favorites table has no unique key on
	   (user_id, object_type, object_id), so always delete first to avoid duplicate rows */
	function SetUserFavorite($objecttype, $objectid, $favorite) {
		$userid = (int)($GLOBALS['userid'] ?? 0);
		$objectid = (int)$objectid;
		if ($userid < 1) { return false; }

		$sqlstring = "delete from favorites where user_id = ? and object_type = ? and object_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'isi', $userid, $objecttype, $objectid);
		MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userid, $objecttype, $objectid]);
		mysqli_stmt_close($stmt);

		if ($favorite) {
			$sqlstring = "insert into favorites (user_id, object_type, object_id) values (?, ?, ?)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, 'isi', $userid, $objecttype, $objectid);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$userid, $objecttype, $objectid]);
			mysqli_stmt_close($stmt);
		}

		return true;
	}

?>

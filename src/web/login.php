<?
 // ------------------------------------------------------------------------------
 // NiDB login.php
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


	define("LEGIT_REQUEST", true);
	
	session_start();
	ob_start(); /* buffer output so the redirects below (PRG, login, logout) work despite the HTML rendered first */
	
	$nologin = true;
 	require "functions.php";
 	require "includes_php.php";
	require_once("phpCAS/CAS.php");
?>

<html>
	<head>
		<link rel="icon" type="image/png" href="images/squirrel.png">
		<title>Login to NiDB</title>
	</head>

<body>
<link rel="stylesheet" type="text/css" href="style.css">
<link rel="stylesheet" type="text/css" href="scripts/semantic/semantic.css">
<script src="scripts/semantic/semantic.min.js"></script>

<noscript>Javascript is required to use NiDB</noscript>
<div id="cookiemessage" style="font-weight:bold; border: 2px solid orange; text-align: center; width: 98%"></div>
<script type="text/javascript">
<!--
function AreCookiesEnabled()
{
    var cookieEnabled = (navigator.cookieEnabled) ? true : false;

    if (typeof navigator.cookieEnabled == "undefined" && !cookieEnabled)
    { 
        document.cookie="testcookie";
        cookieEnabled = (document.cookie.indexOf("testcookie") != -1) ? true : false;
    }
	
	var div = document.getElementById('cookiemessage');
    if (!cookieEnabled) {
		div.innerHTML = 'This site requires cookies to be enabled';
	}
	else {
		div.style.display = 'none';
		div.style.visibility = 'hidden';
	}
};

window.onload = AreCookiesEnabled;
-->
</script>
<?

	/* ----- setup variables ----- */
	$action = GetVariable("action");

	/* credentials are only read from POST, never from the query string (which ends up in access logs) */
	$username = $_POST['username'] ?? '';
	$password = $_POST['password'] ?? '';
	if (!is_string($username)) $username = '';
	if (!is_string($password)) $password = '';

	/* database connection */
	$linki = mysqli_connect($GLOBALS['cfg']['mysqlhost'], $GLOBALS['cfg']['mysqluser'], $GLOBALS['cfg']['mysqlpassword'], $GLOBALS['cfg']['mysqldatabase']) or die ("Could not connect. Error [" . mysqli_error() . "]  File [" . __FILE__ . "] Line [ " . __LINE__ . "]");

	/* connect to CAS if enabled */
	if (!empty($GLOBALS['cfg']['enablecas'])){
		phpCAS::client(CAS_VERSION_2_0, $GLOBALS['cfg']['casserver'], intval($GLOBALS['cfg']['casport']), $GLOBALS['cfg']['cascontext']);
	}
	
	/* login and logout must be POSTed from this site's own forms with the session's CSRF token:
	   this blocks login CSRF (signing a user in to someone else's account) and forced logout */
	$verified = false;
	if (($action == "login") || ($action == "logout")) {
		$verified = ((($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') && VerifyCSRFToken(false));
	}

	/* ----- determine which action to take ----- */
	/* Post/Redirect/GET: every POST ends in a redirect, so a refresh never re-submits the password */
	if ($action == "login") {
		if (!$verified) {
			$_SESSION['loginmessage'] = "Your login could not be verified (the page may have expired). Please try again.";
			RedirectTo("login.php");
		}
		if (!CheckLogin($username, $password)) {
			$_SESSION['loginmessage'] = $GLOBALS['loginerror'] ?? "Incorrect login. Make sure Caps Lock is not on";
			RedirectTo("login.php");
		}
		RedirectTo("index.php");
	}
	elseif ($action =="logout") {
		if (!$verified) {
			$_SESSION['loginmessage'] = "To log out, use the Logout button in the menu.";
			RedirectTo("login.php");
		}
		DoLogout();
	}
	else {
		/* message stashed by a redirect above */
		$loginmessage = $_SESSION['loginmessage'] ?? '';
		unset($_SESSION['loginmessage']);

		if (!empty($GLOBALS['cfg']['enablecas'])){
			$username = AuthenticateCASUser();
			if ($username == "") {
				DisplayLogin("Invalid CAS login");
			}
			else {
				echo "Created the client (session already exists)...<br>";
				phpCAS::setNoCasServerValidation();
				if (phpCAS::checkAuthentication()) {
					$username = phpCAS::getUser();
					echo "Username [" . htmlspecialchars($username ?? '') . "]";
				}
				else {
					phpCAS::forceAuthentication();
				}
				if (DoLogin($username))
					header("Location: index.php");
				else
					DisplayLogin($GLOBALS['loginerror'] ?? "Invalid CAS login");
			}
		}
		else {
			DisplayLogin($loginmessage);
		}
	}

	
	/* -------------------------------------------- */
	/* ------- CheckLogin ------------------------- */
	/* -------------------------------------------- */
	function CheckLogin($username, $password) {
		$validlogin = false;
		if ((AuthenticateUnixUser($username, $password)) && (!$GLOBALS['ispublic'])) {
			Debug(__FILE__, __LINE__,"This is a Unix user account");
			$validlogin = true;
		}
		else {
			Debug(__FILE__, __LINE__,"Not a unix user account");
			if (AuthenticateStandardUser($username, $password)) {
				$validlogin = true;
			}
			else {
				return false;
			}
		}
		
		if ($validlogin) {
			return DoLogin($username);
		}
	}

	
	/* -------------------------------------------- */
	/* ------- DoLogin ---------------------------- */
	/* -------------------------------------------- */
	/* returns true once the session is logged in. Returns false (and sets $GLOBALS['loginerror'])
	   if a first NIS/CAS login would create an account with an invalid username (N51) */
	function DoLogin($username) {
		/* regenerate the session id on successful login to prevent session fixation, and issue a
		   fresh CSRF token so a token seen before login is not valid afterwards */
		session_regenerate_id(true);
		$_SESSION['csrftoken'] = bin2hex(random_bytes(32));

		/* check if they are an admin */
		$sqlstring = "select user_isadmin, user_id, password, user_enabled, user_deleted from users where username = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, "s", $username);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$numrows = mysqli_num_rows($result);
		$userid = $row['user_id'] ?? null;

		/* Unix and CAS logins only prove who the user is, so check here that the account is active. Without
		   this, includes_php.php would log them out again, and CAS would log them in again, forever (N92) */
		unset($_SESSION['pwstamp']);
		if ($numrows > 0) {
			$accounterror = SessionAccountError($row);
			if ($accounterror != "") {
				unset($_SESSION['username'], $_SESSION['validlogin'], $_SESSION['userid']);
				$GLOBALS['loginerror'] = $accounterror;
				return false;
			}
		}

		if (($row['user_isadmin'] ?? '') == '1')
			$isadmin = true;
		else
			$isadmin = false;

		if ($numrows > 0) {
			$sqlstring = "update users set user_lastlogin = now(), user_logincount = user_logincount + 1 where username = ?";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, "s", $username);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
		}
		else {
			/* first NIS/CAS login: the account is created from the external username, so it must be a valid one */
			if (!IsValidUsername($username)) {
				$GLOBALS['loginerror'] = "This username cannot be used in NiDB (allowed: letters, numbers, and . _ @ + -, up to 45 characters). Contact the NiDB administrator.";
				return false;
			}
			$sqlstring = "insert into users (username, login_type, user_lastlogin, user_logincount, user_enabled) values (?, 'NIS', now(), 1, 1)";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, "s", $username);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
		}

		$_SESSION['username'] = $username;
		$_SESSION['validlogin'] = "true";
		$_SESSION['userid'] = $userid;
		/* admin status is not kept in the session: it was stored as the string "true"/"false" (both truthy, N69),
		   and it can change while the user is logged in. Use isAdmin() / isSiteAdmin() / IsAdminUser() */

		$sqlstring = "select instance_id from user_instance where user_id = (select user_id from users where username = ?)";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, "s", $username);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$instanceid = $row['instance_id'] ?? '';
		if ($instanceid == '') {
			$sqlstring = "insert into user_instance (user_id, instance_id) values ((select user_id from users where username = ?),(select instance_id from instance where instance_default = 1))";
			$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
			mysqli_stmt_bind_param($stmt, "s", $username);
			MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username]);

			$sqlstring = "select instance_id from instance where instance_default = 1";
			$result = MySQLiQuery($sqlstring, __FILE__, __LINE__);
			$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
			$instanceid = $row['instance_id'] ?? '';
		}

		$sqlstring = "select instance_name from instance where instance_id = ?";
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, "i", $instanceid);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$instanceid]);
		$row = mysqli_fetch_array($result, MYSQLI_ASSOC);
		$instancename = $row['instance_name'] ?? '';

		$_SESSION['instanceid'] = $instanceid;
		$_SESSION['instancename'] = $instancename;

		return true;
	}

	/* -------------------------------------------- */
	/* ------- DoLogout --------------------------- */
	/* -------------------------------------------- */
	function DoLogout() {
		$_SESSION = array(); /* session_destroy() leaves $_SESSION populated for the rest of the request */
		session_destroy();
		setcookie('MOD_AUTH_CAS', '', time()-1000, '/');
		
		if (!empty($GLOBALS['cfg']['enablecas'])) {
			phpCAS::logoutWithRedirectService($GLOBALS['cfg']['siteurl']);
			echo "You have been logged out of NiDB through CAS. <a href='login.php'>Login</a> again.";
		}
		else {
			/* start a fresh, empty session just to carry the message across the redirect (PRG) */
			session_start();
			session_regenerate_id(true);
			$_SESSION['loginmessage'] = "You have been logged out";
			RedirectTo("login.php");
		}
	}


	/* -------------------------------------------- */
	/* ------- AuthenticateStandardUser ----------- */
	/* -------------------------------------------- */
	function AuthenticateStandardUser($username, $password) {
		/* attempt to authenticate a standard user */
		if ((trim($username) == "") || (trim($password) == ""))
			return false;
			
		/* bound (N51). The password is never passed to the query log: MySQLiBoundQuery gets a placeholder */
		$sqlstring = "select user_id from users where username = ? and password = sha1(?) and user_enabled = 1";
		Debug(__FILE__, __LINE__,"In AuthenticateStandardUser() for user [$username]");
		$stmt = mysqli_prepare($GLOBALS['linki'], $sqlstring);
		mysqli_stmt_bind_param($stmt, 'ss', $username, $password);
		$result = MySQLiBoundQuery($stmt, __FILE__, __LINE__, $sqlstring, [$username, '[password]']);
		$found = (($result) && (mysqli_num_rows($result) > 0));
		mysqli_stmt_close($stmt);
		return $found;
	}
	
	
	/* -------------------------------------------- */
	/* ------- AuthenticateUnixUser --------------- */
	/* -------------------------------------------- */
	function AuthenticateUnixUser($username, $password) {
		
		/* only allow well-formed usernames to reach the shell/NIS lookup below */
		if (($username != "root") && ($username != "") && preg_match('/^[a-z_][a-z0-9_-]{0,49}$/i', $username)) {

			/* attempt to authenticate a unix user */
			$pwent = posix_getpwnam($username);
			$password_hash = $pwent["passwd"];

			if (trim(shell_exec("command -v ypmatch")) != "") {

				//echo "Checkpoint A<br>";

				/* escapeshellarg() prevents shell metacharacters in $username from being interpreted */
				$autharray = explode(":", (string)shell_exec("ypmatch " . escapeshellarg($username) . " passwd"));
				//echo "autharray <br>";
				//PrintVariable($autharray);
				if ($autharray[0] != $username) {
					//echo "Checkpoint B<br>";
					
					return false;
				}
				
				$cryptpw = crypt($password, $autharray[1]);
				
				if($cryptpw == $autharray[1])
					return true;
			}
		}
		
		return false;
	}
	
	
	/* -------------------------------------------- */
	/* ------- AuthenticateCASUser ---------------- */
	/* -------------------------------------------- */
	function AuthenticateCASUser() {
		//phpCAS::setDebug("/tmp/phpCAS.log");
		// Enable verbose error messages. Disable in production!
		//phpCAS::setVerbose(true);		
		//echo "I'm in the AuthenticateCASUser function<br>";
		if(isset($_SESSION)) {
			//phpCAS::client(CAS_VERSION_2_0, $GLOBALS['cfg']['casserver'], intval($GLOBALS['cfg']['casport']), $GLOBALS['cfg']['cascontext'], false);
			echo "Created the client (session already exists)...<br>";
			phpCAS::setNoCasServerValidation();
			if (phpCAS::checkAuthentication()) {
				$username = phpCAS::getUser();
				//echo "Username [$username]";
				return $username;
			}
			else {
				phpCAS::forceAuthentication();
			}
		}
		phpCAS::setNoCasServerValidation();
		//echo "Set the no server validation...<br>";
		//actually authenticate
		if (phpCAS::checkAuthentication()) {
			//echo "Already authenticated...<br>";
		}
		else {
			//echo "NOT already authenticated...<br>";
			phpCAS::forceAuthentication();
			# We'll never get back to this point! because CAS will redirect back to login.php with no POST variables passed in...
			echo "Did the authentication...<br>";
		}
		return '';
	}

	
	/* -------------------------------------------- */
	/* ------- DisplayLogin ----------------------- */
	/* -------------------------------------------- */
	function DisplayLogin($message) {
		?>
		<style>
			.center-screen {
				display: flex;
				justify-content: center;
				align-items: center;
				text-align: center;
				min-height: 100vh;
			}
		</style>
		
		<div class="center-screen">
			<form method="post" action="login.php" class="ui form">
				<input type="hidden" name="action" value="login">
				<?=CSRFTokenField()?>

				<div class="ui raised compact segment">
					<? if ($message != "") { ?>
					<div class="ui center aligned inverted tertiary red segment">
						<?=htmlspecialchars($message ?? '')?>
					</div>
					<? } ?>
						<img class="ui medium centered image" src="images/NIDB_logo.png">
						<br><br>
						<? if (!empty($GLOBALS['cfg']['enablecas'])) { ?>
							<input class="ui primary button" type="submit" value="Login with CAS">
						<?
							}
							else {
						?>
						<table cellspacing="5" cellpadding="5">
							<tr>
								<td>
									<div class="ui header">
										Username
									</div>
								</td>
								<td>
									<input type="text" name="username" maxlength="50" autofocus="autofocus">
								</td>
							</tr>
							<tr>
								<td>
									<div class="ui header">
										Password
									</div>
								</td>
								<td>
									<input type="password" name="password" maxlength="50">
								</td>
							</tr>
							
							<tr>
								<td>
									<? if (!empty($GLOBALS['cfg']['ispublic'])) { ?>
									<? if (($GLOBALS['cfg']['allowselfsignup'] ?? '0') == '1') { ?>New user? <a href="signup.php">Sign up</a>.<br><? } ?>
									Forgot password? <a href="signup.php?a=r">Reset it</a>.
									<? } ?>
								</td>
								<td align="right">
									<input class="ui primary button" type="submit" value="Login">
								</td>
							</tr>
						</table>
						<?
							}
						?>
				</div>
				
				<? if (!empty($GLOBALS['cfg']['ispublic'])) { ?>
				<div class="ui segment">
					<table>
						<tr>
							<td width="500px">
								<span style="font-size:10pt; color: #444">
								<b>Interested in NeuroInformatics Database?</b> <span style="font-size:8pt">This instance of NiDB is hosted by the <a href="http://www.nrc-iol.org/">Olin Neuropsychiatry Research Center</a> and <a href="http://www.harthosp.org">Hartford Hospital</a><br></span>
								<ul>
									<li><b>Want to share data?</b> <span style="font-size:8pt">Contact gregory.book@hhchealth.org</span>
									<li><b>NiDB is open source</b> <span style="font-size:8pt">Download on <a href="https://github.com/gbook/nidb">github</a></span>
								</ul>
								</span>
							</td>
						</tr>
					</table>
				</div>
				<? } ?>
			</form>
		</div>
		
		<div style="position:absolute; bottom:5; width:95%; height: 30px; padding:10px">
			<table width="100%" cellspacing="0" cellpadding="6">
				<tr>
					<td align="left" style="font-size:8pt; color: #555">
						NiDB v<?=htmlspecialchars($GLOBALS['cfg']['version'] ?? '')?> on <?=htmlspecialchars($_SERVER['HTTP_HOST'] ?? '')?>
					</td>
				</tr>
			</table>
		</div>
		<?
	}
?>
</body>
<? ob_end_flush(); ?>

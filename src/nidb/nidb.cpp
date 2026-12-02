/* ------------------------------------------------------------------------------
  NIDB nidb.cpp
  Copyright (C) 2004 - 2025
  Gregory A Book <gregory.book@hhchealth.org> <gregory.a.book@gmail.com>
  Olin Neuropsychiatry Research Center, Hartford Hospital
  ------------------------------------------------------------------------------
  GPLv3 License:

  This program is free software: you can redistribute it and/or modify
  it under the terms of the GNU General Public License as published by
  the Free Software Foundation, either version 3 of the License, or
  (at your option) any later version.

  This program is distributed in the hope that it will be useful,
  but WITHOUT ANY WARRANTY; without even the implied warranty of
  MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
  GNU General Public License for more details.

  You should have received a copy of the GNU General Public License
  along with this program.  If not, see <http://www.gnu.org/licenses/>.
  ------------------------------------------------------------------------------ */

#include "nidb.h"

/* ---------------------------------------------------------- */
/* --------- nidb ------------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Default constructor
 */
nidb::nidb()
{
    pid = QCoreApplication::applicationPid();
    debug = false;
}


/* ---------------------------------------------------------- */
/* --------- nidb ------------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief nidb::nidb
 * @param m Module name
 * @param c true if executable is being run from the cluster
 */
nidb::nidb(QString m, bool c)
{
    module = m;
    runningFromCluster = c;
    debug = false;

    pid = QCoreApplication::applicationPid();

    LoadConfig();
}


/* ---------------------------------------------------------- */
/* --------- GetBuildString --------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief nidb::GetBuildString
 * @return The build string
 */
QString nidb::GetBuildString() {
    return QString("   NiDB version %1.%2.%3\n   Build date [%4 %5]\n   C++ [%6]\n   Qt compiled [%7]\n   Qt runtime [%8]\n   Build system [%9]").arg(VERSION_MAJ).arg(VERSION_MIN).arg(BUILD_NUM).arg(__DATE__).arg(__TIME__).arg(__cplusplus).arg(QT_VERSION_STR).arg(qVersion()).arg(QSysInfo::buildAbi());
}


/* ---------------------------------------------------------- */
/* --------- GetVersion ------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief nidb::GetVersion
 * @return The NiDB version
 */
QString nidb::GetVersion() {
    return QString("version%1.%2.%3").arg(VERSION_MAJ).arg(VERSION_MIN).arg(BUILD_NUM);
}


/* ---------------------------------------------------------- */
/* --------- LoadConfig ------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Load the nidb config file
 * @return true if successful, false otherwise
 */
bool nidb::LoadConfig() {

    if (configLoaded) return 1;

    /* get the directory in which this application binary lives */
    QString binpath = QCoreApplication::applicationDirPath();

    /* list of possible locations for the config file */
    QStringList files;
    if (runningFromCluster)
        files << binpath + "/nidb-cluster.cfg";
    else
        files
            << "/etc/nidb/nidb.cfg"
            << binpath + "/nidb.cfg"
            << binpath + "/../nidb.cfg"
            << binpath + "/../../nidb.cfg"
            << binpath + "/../../../nidb.cfg"
            << binpath + "/../../prod/programs/nidb.cfg"
            << binpath + "/../../../../prod/programs/nidb.cfg"
            << binpath + "/../programs/nidb.cfg"
            << "/nidb/nidb.cfg"
            << "/nidb/bin/nidb.cfg"
            << "/home/nidb/programs/nidb.cfg"
            << "/nidb/programs/nidb.cfg"
            << "M:/programs/nidb.cfg";

    QFile f;
    bool found = false;
    for (int i=0;i<files.size();i++) {
        QFileInfo finfo(files[i]);
        QString abspath = finfo.absoluteFilePath();
        if (f.exists(abspath)) {
            f.setFileName(abspath);
            found = true;
        }
    }

    if (!found) {
        Print("Config file not found");
        return false;
    }

    if (!runningFromCluster)
        Print("Loading config file " + f.fileName(), false, true);

    /* open and read the config file */
    if (f.open(QIODevice::ReadOnly | QIODevice::Text)) {

        QTextStream in(&f);
        int lineno = 0;
        while (!in.atEnd()) {
            QString line = in.readLine();
            lineno++;
            if ((line.trimmed().size() > 0) && (line.at(0) != '#')) {
                QStringList parts = line.split(" = ");
                if (parts.size() >= 2) {
                    QString var = parts[0].trimmed();
                    QString value = parts[1].trimmed();
                    var.remove('[').remove(']');
                    if (var != "")
                        cfg[var] = value;
                }
                else {
                    Print(QString("Weird config file entry [%1] on line [%2]").arg(line.trimmed()).arg(lineno));
                }
            }
        }
        f.close();
        configLoaded = true;

        if (!runningFromCluster)
            Print("[\033[0;32mOk\033[0m]");

        return true;
    }
    else {
        Print("[\033[0;31mError\033[0m]");
        return false;
    }
}


/* ---------------------------------------------------------- */
/* --------- DatabaseConnect -------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Connect to a database
 * @param cluster True if the executable is running on the cluster
 * @return true if successful, false otherwise
 */
bool nidb::DatabaseConnect(bool cluster) {

    if (!cluster) Print("Connecting to database", false, true);

    if (cfg["debug"].toInt())
        qDebug()<< QSqlDatabase::drivers();

    db = QSqlDatabase::addDatabase("QMYSQL");
    db.setHostName(cfg["mysqlhost"]);
    db.setDatabaseName(cfg["mysqldatabase"]);
    if (cluster) {
        db.setUserName(cfg["mysqlclusteruser"]);
        db.setPassword(cfg["mysqlclusterpassword"]);
    }
    else {
        db.setUserName(cfg["mysqluser"]);
        db.setPassword(cfg["mysqlpassword"]);
    }

    if (db.open()) {
        if (!cluster)
            Print("[\033[0;32mOk\033[0m]");
        return true;
    }
    else {
        QString err = "[\033[0;31mError\033[0m]\n\tUnable to connect to database. Error message [" + db.lastError().text() + "]";

        FatalError(err);
        return false;
    }
}


/* ---------------------------------------------------------- */
/* --------- FatalError ------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Exit the program with a fatal error
 * @param err The error message
 */
void nidb::FatalError(QString err) {
    Print(err);
    exit(0);
}


/* ---------------------------------------------------------- */
/* --------- ModuleGetNumThreads ---------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Get the number of threads for the currently selected module
 * @return The number of module threads
 */
int nidb::ModuleGetNumThreads() {
    int numThreads = 0;

    if (module == "fileio") {
        if (cfg["modulefileiothreads"] == "") numThreads = 1;
        else numThreads = cfg["modulefileiothreads"].toInt();
    }
    else if (module == "export") {
        if (cfg["moduleexportthreads"] == "") numThreads = 1;
        else numThreads = cfg["moduleexportthreads"].toInt();
    }
    else if (module == "exportnonimaging") {
        if (cfg["moduleexportnonimagingthreads"] == "") numThreads = 1;
        else numThreads = cfg["moduleexportnonimagingthreads"].toInt();
    }
    else if ((module == "parsedicom") || (module == "import")) {
        numThreads = 1;
    }
    else if (module == "mriqa") {
        if (cfg["modulemriqathreads"] == "") numThreads = 1;
        else numThreads = cfg["modulemriqathreads"].toInt();
    }
    else if (module == "pipeline") {
        if (cfg["modulepipelinethreads"] == "") numThreads = 1;
        else numThreads = cfg["modulepipelinethreads"].toInt();
    }
    else if (module == "pipelinecontainer") {
        /* builds run as cluster jobs, so one instance is enough */
        numThreads = 1;
    }
    else if (module == "minipipeline") {
        if (cfg["moduleminipipelinethreads"] == "") numThreads = 1;
        else numThreads = cfg["moduleminipipelinethreads"].toInt();
    }
    else if (module == "qc") {
        if (cfg["moduleqcthreads"] == "") numThreads = 1;
        else numThreads = cfg["moduleqcthreads"].toInt();
    }
    else if (module == "upload") {
        if (cfg["moduleuploadthreads"] == "") numThreads = 1;
        else numThreads = cfg["moduleuploadthreads"].toInt();
    }
    else if (module == "backup") {
        numThreads = 1;
    }
    else if (module == "modulemanager") {
        numThreads = 1;
    }
    else if (module == "maintenance") {
        /* always single-threaded: parallel instances would run concurrent database dumps and directory cleanups.
           cfg[modulemaintenancethreads] is ignored */
        numThreads = 1;
    }
    else if (module == "cluster") {
        /* the node monitor checks all nodes in parallel itself, and runs every minute */
        numThreads = 1;
    }
    else if (module == "audit") {
        if (cfg["moduleauditthreads"] == "") numThreads = 1;
        else numThreads = cfg["moduleauditthreads"].toInt();
    }
    else if (module == "remoteimport") {
        if (cfg["moduleremoteimportthreads"] == "") numThreads = 1;
        else numThreads = cfg["moduleremoteimportthreads"].toInt();
    }

    //WriteLog(QString("ModuleGetNumThreads() returned [%1] threads for module [%2]").arg(numThreads).arg(module));
    return numThreads;
}


/* ---------------------------------------------------------- */
/* --------- ModuleGetNumLockFiles -------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Find the number of lock files for this module
 * @return The number of existing lock files for this module
 */
qint64 nidb::ModuleGetNumLockFiles() {
    QDir dir;
    dir.setPath(cfg["lockdir"]);

    QString lockfileprefix = QString("%1.*").arg(module);
    QStringList filters;
    filters << lockfileprefix;

    QStringList files = dir.entryList(filters);
    qint64 numlocks = files.size();

    Print(QString("Found [%1] lockfiles for module [%2]").arg(numlocks).arg(module));
    //WriteLog(QString("ModuleGetNumLockFiles() found [%1] lockfiles for module [%2]").arg(numlocks).arg(module));

    return numlocks;
}


/* ---------------------------------------------------------- */
/* --------- ModuleCreateLockFile --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Create a lock file for this module. Each lock file has a file extension with the current process's PID
 * @return True if successful, false otherwise
 */
bool nidb::ModuleCreateLockFile() {
    qint64 pid = 0;
    pid = QCoreApplication::applicationPid();

    lockFilepath = QString("%1/%2.%3").arg(cfg["lockdir"]).arg(module).arg(pid);

    Print("Creating lock file [" + lockFilepath + "]",false, true);
    QFile f(lockFilepath);
    if (f.open(QIODevice::WriteOnly | QIODevice::Text)) {
        QString d = CreateCurrentDateTime();
        QTextStream fs(&f);
        fs << d;
        f.close();
        Print("[\033[0;32mOk\033[0m]");
        return 1;
    }
    else {
        Print("[\033[0;31mError\033[0m]");
        return 0;
    }
}


/* ---------------------------------------------------------- */
/* --------- ModuleClearLockFiles --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Remove all lock files for this module
 * @return true if successful, false otherwise
 */
bool nidb::ModuleClearLockFiles() {

    Print("Clearing lock files [" + lockFilepath + "]",false, true);
    //QString s = QString("rm -v %1/%2*").arg(cfg["lockdir"]).arg(module);
    //SystemCommand(s, true);
    QString m;
    if (!SafeDeletePath(cfg["lockdir"], cfg["lockdir"], "*", m))
        Print(QString("Error deleting lock files [%1]").arg(m));

    Print("[\033[0;32mOk\033[0m]");

    return true;
}


/* ---------------------------------------------------------- */
/* --------- ModuleCreateLogFile ---------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Create a log file for this module
 * @return true if successful, false otherwise
 */
bool nidb::ModuleCreateLogFile () {
    logFilepath = QString("%1/%2%3.log").arg(cfg["logdir"]).arg(module).arg(CreateLogDate());
    log.setFileName(logFilepath);

    Print("Creating log file [" + logFilepath + "]",false, true);
    if (log.open(QIODevice::WriteOnly | QIODevice::Text | QIODevice::Unbuffered)) {
        QString padding = "";
        if (pid < 1000) padding = "";
        else if (pid < 10000) padding = " ";
        else padding = "  ";
        log.write(GetBuildString().toLatin1());

        if (cfg["debug"].toInt())
            log.write("\nDebug mode");
        else
            log.write("\nNot debug mode");

        Print("[\033[0;32mOk\033[0m]");
        return 1;
    }
    else {
        Print("[\033[0;31mError\033[0m]");
        return 0;
    }
}


/* ---------------------------------------------------------- */
/* --------- ModuleDeleteLockFile --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Delete the lock file associated with this module
 */
void nidb::ModuleDeleteLockFile() {

    Print("Deleting lock file [" + lockFilepath + "]",false, true);

    QString m;
    if (SafeDeletePath(lockFilepath, cfg["lockdir"], m)) {
        Print("[\033[0;32mOk\033[0m]");
        Log("Successfully removed lock file [" + lockFilepath + "]");
    }
    else {
        Print("[\033[0;31mError\033[0m]");
        Log("Error removing lock file [" + lockFilepath + "]");
    }
}


/* ---------------------------------------------------------- */
/* --------- ModuleRemoveLogFile ---------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Delete the log file for this module
 * @param true if this log file should not be deleted
 */
void nidb::ModuleRemoveLogFile(bool keepLog) {

    if (!keepLog) {
        Print("Deleting log file [" + logFilepath + "]",false, true);
        QString m;
        if (SafeDeletePath(logFilepath, cfg["logdir"], m))
            Print("[\033[0;32mOk\033[0m]");
        else
            Print("[\033[0;31mError\033[0m]");
    }
    else
        Print("Keeping log file [" + logFilepath + "]");
}


/* ---------------------------------------------------------- */
/* --------- SQLQuery --------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Execute a SQL query and return the result
 * @param q QSqlQuery object must already be prepared and bound before being passed to this function
 * @param function C++ function which called this function (for debugging purposes in case the SQL query fails). Pass the macro __FUNCTION__ as a parameter
 * @param file Source code file which called this function (for debugging purposes in case the SQL query fails). Pass the macro __FILE__ as a parameter
 * @param line Line in the source code file that called this function (for debugging purposes in case the SQL query fails). Pass the macro __LINE__ as a parameter
 * @param success Optional pointer to a bool. If null (the default), the program exits on a SQL error. If non-null, it is set to the result of the query and the caller decides what to do. The error is written to the log and the error_log table either way
 * @param batch true if running in batch mode
 * @return The QString representation of the executed query
 */
QString nidb::SQLQuery(QSqlQuery &q, QString function, QString file, int line, bool *success, bool batch) {

    /* get the SQL string that will be run */
    QString sql = q.executedQuery();
    QVariantList list = q.boundValues();
    for (int i=0; i < list.size(); ++i) {
        sql += QString(" [" + list.at(i).toString() + "]");
    }

    /* debugging */
    if (cfg["debug"].toInt()) {
        Log(sql);
    }

    /* run the query */
    if (batch ? q.execBatch(QSqlQuery::ValuesAsRows) : q.exec()) {
        if (success) *success = true;
        return sql;
    }

    /* if we get to this point, there is a SQL error. Always log it, whether or not the
       caller is checking 'success' */
    QString err = QString("SQL ERROR (Module: %1 Function: %2 File: %3 Line: %4)\n\nSQL (1) [%5]\n\nSQL (2) [%6]\n\nDatabase error [%7]\n\nDriver error [%8]").arg(module).arg(function).arg(file).arg(line).arg(sql).arg(q.executedQuery()).arg(q.lastError().databaseText()).arg(q.lastError().driverText());
    //SendEmail(cfg["adminemail"], "SQL error", err);
    qDebug() << err;
    qDebug() << q.lastError();
    Log(err);

    /* record error in error_log */
    QSqlQuery q2;
    q2.prepare("insert into error_log (error_hostname, error_type, error_source, error_module, error_date, error_message) values ('localhost', 'sql', 'backend', :module, now(), :msg)");
    q2.bindValue(":module", file);
    q2.bindValue(":msg", err);
    q2.exec();

    /* the caller opted in to error checking, so let it decide what to do next */
    if (success) {
        *success = false;
        return sql;
    }

    Log("SQL error, exiting program");
    exit(1); // legacy behavior: nobody is checking 'success', so fail loudly
}


/* ---------------------------------------------------------- */
/* --------- BuildInClause ---------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Build a list of named placeholders for a SQL "in (...)" clause and record the values to bind
 * @param prefix Placeholder prefix. "prot" gives ":prot0, :prot1, ..."
 * @param values Values to bind, one placeholder each
 * @param binds Placeholder → value map, appended to. Bind after prepare() with BindValues()
 * @return The comma-separated placeholder list
 */
QString nidb::BuildInClause(QString prefix, QStringList values, QVariantMap &binds) {
    QStringList placeholders;
    for (int i=0; i<values.size(); i++) {
        QString ph = QString(":%1%2").arg(prefix).arg(i);
        placeholders << ph;
        binds[ph] = values[i];
    }
    return placeholders.join(", ");
}


/* ---------------------------------------------------------- */
/* --------- BindValues ------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Bind all placeholder/value pairs to a prepared query
 */
void nidb::BindValues(QSqlQuery &q, const QVariantMap &binds) {
    for (auto it = binds.constBegin(); it != binds.constEnd(); ++it)
        q.bindValue(it.key(), it.value());
}


/* ---------------------------------------------------------- */
/* --------- ModuleCheckIfActive ---------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check if this module is enabled and should be running
 * @return true if active, false otherwise
 */
bool nidb::ModuleCheckIfActive() {

    QSqlQuery q;
    q.prepare("select * from modules where module_name = :module and module_isactive = 1");
    q.bindValue(":module", module);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

    if (q.size() < 1) {
        //WriteLog("ModuleCheckIfActive() returned false");
        return false;
    }
    else {
        //WriteLog("ModuleCheckIfActive() returned true");
        return true;
    }
}


/* ---------------------------------------------------------- */
/* --------- ModuleDBCheckIn -------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check this module into the database to let the system know it is running. This should be done when starting the module.
 */
void nidb::ModuleDBCheckIn() {
    Print("Checking module into database",false, true);
    QSqlQuery q;
    q.prepare("update modules set module_laststart = now(), module_status = 'running', module_numrunning = module_numrunning + 1 where module_name = :module");
    q.bindValue(":module", module);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

    if (q.numRowsAffected() > 0) {
        Print("[\033[0;32mOk\033[0m]");
    }
    else {
        Print("[\033[0;31mError\033[0m]");
    }

    /* check if the module should be in a debug state */
    q.prepare("select module_debug from modules where module_name = :module");
    q.bindValue(":module", module);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        if (q.value("module_debug").toBool())
            cfg["debug"] = "1";
    }

    /* check if the module should keep the log file */
    q.prepare("select module_keeplog from modules where module_name = :module");
    q.bindValue(":module", module);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        if (q.value("module_keeplog").toBool())
            cfg["keeplog"] = "1";
    }

}


/* ---------------------------------------------------------- */
/* --------- ModuleDBCheckOut ------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check this module out of the database. This should be done when exiting the module.
 */
void nidb::ModuleDBCheckOut() {
    QSqlQuery q;
    q.prepare("update modules set module_laststop = now(), module_status = 'stopped', module_numrunning = module_numrunning - 1 where module_name = :module");
    q.bindValue(":module", module);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

    q.prepare("delete from module_procs where module_name = :module and process_id = :pid");
    q.bindValue(":module", module);
    q.bindValue(":pid", pid);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

    Log("Module checked out of database");
    Print("Module checked out of database");
}


/* ---------------------------------------------------------- */
/* --------- ModuleRunningCheckIn --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief This is a "deadman's switch". If the module doesn't check in
   after a certain period of time, the module process is assumed to
   have died and is reset so it can start again
 */
void nidb::ModuleRunningCheckIn() {

    Print(".",false);
    Debug("Module running check-in");

    QSqlQuery q;
    if (!checkedin) {
        q.prepare("insert ignore into module_procs (module_name, process_id) values (:module, :pid)");
        q.bindValue(":module", module);
        q.bindValue(":pid", pid);
        SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        checkedin = true;
    }

    /* update the checkin time */
    q.prepare("update module_procs set last_checkin = now() where module_name = :module and process_id = :pid");
    q.bindValue(":module", module);
    q.bindValue(":pid", pid);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- InsertAnalysisEvent ---------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Insert an analysis event in the analysis table
 * @param analysisid AnalysisRowID
 * @param pipelineid PipelineRowID
 * @param pipelineversion pipeline version
 * @param studyid StudyRowID
 * @param event event code
 * @param message Event message
 */
void nidb::InsertAnalysisEvent(qint64 analysisid, int pipelineid, int pipelineversion, int studyid, QString event, QString status, QString message) {

    /* possible analysis events
     *
     * setup_createDirectory
     * setup_getData
     * setup_copyDependency
     * setup_writeScript
     * setup_submitToCluster
     *
     * cluster_stepCheckIn
     *
     * status_started
     * status_complete
     * status_supplementComplete
     * status_recheck
     *
     * manage_createLink
     * manage_delete
     * manage_copy
     */


    QSqlQuery q;
    q.prepare("insert into analysis_history (analysis_id, pipeline_id, pipeline_version, study_id, analysis_event, analysis_hostname, event_status, event_message) values (:analysisid, :pipelineid, :pipelineversion, :studyid, :event, :hostname, :status, :message)");
    q.bindValue(":analysisid", analysisid);
    q.bindValue(":pipelineid", pipelineid);
    q.bindValue(":pipelineversion", pipelineversion);
    q.bindValue(":studyid", studyid);
    q.bindValue(":event", event);
    q.bindValue(":status", status);
    q.bindValue(":hostname", QHostInfo::localHostName());
    q.bindValue(":message", message);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- LogAnalysisEvent ------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief nidb::LogAnalysisEvent
 * @param analysisid
 * @param event
 * @param status
 * @param message
 * @param hostname
 */
QString nidb::LogAnalysisEvent(qint64 analysisid, AnalysisEvent event, LogStatus status, int stepNumber, QString message, QString hostname) {

    QString str;

    if (analysisid < 0)
        return str;

    /* clean up log variables */
    if (stepNumber < 1)
        stepNumber = 0;
    if (hostname == "")
        hostname = QHostInfo::localHostName();

    /* convert enums to strings */
    QString statusStr;
    switch (status) {
        case LogStatus::error: statusStr = "error"; break;
        case LogStatus::neutral: statusStr = "neutral"; break;
        case LogStatus::success: statusStr = "success"; break;
        case LogStatus::warning: statusStr = "warning"; break;
    }

    QString eventStr;
    switch (event) {
        case AnalysisEvent::ClusterCheckinStep: eventStr = "cluster_checkinStep"; break;
        case AnalysisEvent::ManageCopy: eventStr = "manage_copy"; break;
        case AnalysisEvent::ManageCreateLink: eventStr = "manage_createLink"; break;
        case AnalysisEvent::ManageDelete: eventStr = "manage_delete"; break;
        case AnalysisEvent::SetupCheckIfOkToRun: eventStr = "setup_checkIfOkToRun"; break;
        case AnalysisEvent::SetupDependencyCheck: eventStr = "setup_dependencyCheck"; break;
        case AnalysisEvent::SetupDependencyCopy: eventStr = "setup_dependencyCopy"; break;
        case AnalysisEvent::SetupCreateAnalysis: eventStr = "setup_createAnalysis"; break;
        case AnalysisEvent::SetupCreateDirectory: eventStr = "setup_createDirectory"; break;
        case AnalysisEvent::SetupDataCheckSummary: eventStr = "setup_dataCheckSummary"; break;
        case AnalysisEvent::SetupDataDownloadSummary: eventStr = "setup_dataDownloadSummary"; break;
        case AnalysisEvent::SetupDataStepCheck: eventStr = "setup_dataStepCheck"; break;
        case AnalysisEvent::SetupDataStepDownload: eventStr = "setup_dataStepDownload"; break;
        case AnalysisEvent::SetupStudyPrecheck: eventStr = "setup_studyPrecheck"; break;
        case AnalysisEvent::SetupSubmitToCluster: eventStr = "setup_submitToCluster"; break;
        case AnalysisEvent::SetupSummary: eventStr = "setup_summary"; break;
        case AnalysisEvent::SetupWriteJobScript: eventStr = "setup_writeJobScript"; break;
        case AnalysisEvent::StatusAnalysisStepCheckin: eventStr = "status_analysisStepCheckin"; break;
        case AnalysisEvent::StatusAnalysisComplete: eventStr = "status_analysisComplete"; break;
        case AnalysisEvent::StatusAnalysisStarted: eventStr = "status_analysisStarted"; break;
        case AnalysisEvent::StatusCheckSuccessFiles: eventStr = "status_checkSuccessFiles"; break;
        case AnalysisEvent::StatusRecheckComplete: eventStr = "status_recheckComplete"; break;
        case AnalysisEvent::StatusRerunComplete: eventStr = "status_analysisRerunComplete"; break;
        case AnalysisEvent::StatusRerunStarted: eventStr = "status_analysisRerunStarted"; break;
        case AnalysisEvent::StatusSupplementComplete: eventStr = "status_supplementComplete"; break;
        case AnalysisEvent::StatusSupplementStarted: eventStr = "status_supplementStarted"; break;
        case AnalysisEvent::StatusUpdateFileList: eventStr = "status_updateFileList"; break;
        case AnalysisEvent::StatusResultScript: eventStr = "status_resultScript"; break;
    }

    QSqlQuery q;
    q.prepare("insert into analysis_log (analysis_id, analysislog_event, analysislog_eventstatus, step_number, analysislog_message, analysislog_hostname) values (:analysisid, :event, :status, :stepnum, :message, :hostname)");
    q.bindValue(":analysisid", analysisid);
    q.bindValue(":event", eventStr);
    q.bindValue(":status", statusStr);
    q.bindValue(":stepnum", stepNumber);
    if (message == "") q.bindValue(":message", QVariant(QMetaType::fromType<QString>())); else q.bindValue(":message", message); // insert null if blank
    q.bindValue(":hostname", hostname);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

    str = QString("Step %1 - Event [%2]  Status [%3]  Message [%4]").arg(stepNumber).arg(eventStr).arg(statusStr).arg(message);

    return str;
}


/* ---------------------------------------------------------- */
/* --------- Log -------------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Record a log message
 * @param msg The message
 * @param func The function which called this Log() function (pass the __FUNCTION__ macro)
 * @param wrap 0 for no text wrapping. An integer greater than 0 to wrap text at a specified column
 * @param timeStamp true to include a timestampe in the Log, false otherwise
 * @return
 */
QString nidb::Log(QString msg, QString func, int wrap, bool timeStamp) {
    if (func.trimmed() != "")
        msg = func + "() " + msg;

    if (msg.trimmed() != "") {
        if (wrap > 0)
            msg = WrapText(msg, wrap);
        if (log.isWritable()) {
            bool success;
            if (timeStamp)
                success = log.write(QString("\n[%1][%2] %3").arg(CreateCurrentDateTime()).arg(pid).arg(msg).toLatin1());
            else
                success = log.write(QString("%3").toLatin1());

            if (!success)
                Print("Unable to write to log file!");
        }
        else {
            Print("Unable to write to log file. Logfile may not exist yet? Tried to write [" + msg + "] to [" + log.fileName() + "]");
        }
    }

    return msg;
}


/* ---------------------------------------------------------- */
/* --------- Debug ------------------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Similar to the Log() function, except this function only logs a message if the NiDB is in debug mode
 * @param msg
 * @param func
 * @param wrap
 * @param timeStamp
 * @return
 */
QString nidb::Debug(QString msg, QString func, int wrap, bool timeStamp) {
    if (cfg["debug"].toInt() || debug) {
        if (func.trimmed() != "")
            msg = func + "() " + msg;

        if (msg.trimmed() != "") {
            if (wrap > 0)
                msg = WrapText(msg, wrap);
            if (log.isWritable()) {
                bool success;
                if (timeStamp)
                    success = log.write(QString("\n[%1][%2] %3").arg(CreateCurrentDateTime()).arg(pid).arg(msg).toLatin1());
                else
                    success = log.write(QString("%3").toLatin1());

                if (!success)
                    Print("Unable to write to log file!");
            }
            else {
                Print("Unable to write to log file. Maybe the logfile hasn't been created yet? Tried to write [" + msg + "] to [" + log.fileName() + "]");
            }
        }
    }

    return msg;
}


/* ---------------------------------------------------------- */
/* --------- SendEmail -------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Send email using curl, from the command line
 * @param to To email
 * @param subject Subject line
 * @param body Body of the message
 * @return
 */
bool nidb::SendEmail(QString to, QString subject, QString body) {

    /* get email config variables. Copy the server name first; calling replace() directly on cfg[...]
       would modify the stored config value */
    QString smtpServer = cfg["emailserver"];
    smtpServer.replace("tls://","");
    int smtpPort = cfg["emailport"].toInt();
    QString fromEmail = cfg["emailfrom"];
    //QString smtpUsername = cfg["emailusername"];
    //QString smtpPassword = cfg["emailpassword"];
    QString siteName = cfg["sitename"];

    /* write the message under tmpdir, so SafeDeletePath (which only deletes within tmpdir) can remove it */
    QString tmpMailFilePath = cfg["tmpdir"] + "/" + GenerateRandomString(15) + ".eml";

    /* a newline in the subject would end the header early (header injection) */
    subject.replace(QRegularExpression("[\\r\\n]+"), " ");

    /* create the curl command. Arguments are quoted because SystemCommand runs through sh -c */
    QString smtpUrl = QString("smtp://%1").arg(smtpServer);
    if (smtpPort > 0)
        smtpUrl += QString(":%1").arg(smtpPort);
    QString curlCmd = QString("curl -sS %1 --mail-from %2 --mail-rcpt %3 --upload-file %4 2>&1").arg(ShellQuote(smtpUrl), ShellQuote(fromEmail), ShellQuote(to), ShellQuote(tmpMailFilePath));

    /* SMTP requires CRLF line endings and a blank CRLF line between the headers and the body. curl uploads
       the file as-is, so with bare LFs there is no header/body separator: strict servers treat the whole
       message as headers, keep the Subject, and drop the body. curl adds the terminating "." line itself */
    QString message = QString("From: NiDB (%1) <%2>\r\nTo: %3\r\nSubject: %4\r\nDate: %5\r\nMIME-Version: 1.0\r\nContent-Type: text/html; charset=\"utf-8\"\r\n\r\n").arg(siteName, fromEmail, to, subject, QDateTime::currentDateTime().toString(Qt::RFC2822Date));
    QString crlfBody = body;
    crlfBody.replace("\r\n", "\n").replace("\r", "\n").replace("\n", "\r\n");
    message += crlfBody + "\r\n";

    if (!WriteTextFile(tmpMailFilePath, message, false)) {
        Log(QString("Unable to write temporary email file [%1]").arg(tmpMailFilePath));
        return false;
    }

    /* send the email. With -sS, curl prints nothing on success and "curl: (N) ..." on error (to stderr,
       hence the 2>&1 - SystemCommand only captures stdout) */
    QString result = SystemCommand(curlCmd, true).trimmed();
    Print(result);
    bool sent = !result.contains("curl: (");
    if (!sent)
        Log(QString("Error sending email to [%1]: %2").arg(to).arg(result));

    QString m;
    if (!SafeDeletePath(tmpMailFilePath, cfg["tmpdir"], m))
        Log(QString("Error deleting path [%1]  error message [%2]").arg(tmpMailFilePath).arg(m));

    return sent;
}


/* ---------------------------------------------------------- */
/* --------- InsertSubjectChangeLog ------------------------- */
/* ---------------------------------------------------------- */
void nidb::InsertSubjectChangeLog(QString username, QString uid, QString newuid, QString changetype, QString log) {
    QSqlQuery q;
    q.prepare("insert ignore into changelog_subject (username, change_date, changetype, uid, newuid, log) values (:username, now(), :changetype, :uid, :newuid, :log)");
    q.bindValue(":username", username);
    q.bindValue(":changetype", changetype);
    q.bindValue(":uid", uid);
    q.bindValue(":newuid", newuid);
    q.bindValue(":log", log);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- GetPrimaryAlternateUID ------------------------- */
/* ---------------------------------------------------------- */
QString nidb::GetPrimaryAlternateUID(qint64 subjectid, qint64 enrollmentid) {

    if ((subjectid < 1) || (enrollmentid < 1))
        return "";

    QSqlQuery q;
    q.prepare("select * from subject_altuid where subject_id = :subjectid and enrollment_id = :enrollmentid order by isprimary limit 1");
    q.bindValue(":subjectid", subjectid);
    q.bindValue(":enrollmentid", enrollmentid);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        QString altuid = q.value("altuid").toString();
        bool isprimary = q.value("isprimary").toBool();
        if (isprimary) {
            Log("Found primary alternate ID [" + altuid + "]");
            return altuid;
        }
    }

    return "";
}


/* ---------------------------------------------------------- */
/* --------- CreateUID -------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Create a unique ID (UID) in the form S1234ABC. This is also used for project UIDs. This function tries to avoid inappropriate words spelled out using the random letters.
 * @param prefix the letter prefix. Normally 'S'
 * @param numletters the number of letters in the UID, normally 3
 * @return A valid UID
 */
QString nidb::CreateUID(QString prefix, int numletters) {

    QString newID;
    QString letters("ABCDEFGHIJKLMNOPQRSTUVWXYZ");
    QString numbers("0123456789");
    QChar C1, C2, C3, C4, C5, C6, C7, C8;

    QStringList badarray;
    badarray << "fuck" << "shit" << "piss" << "tits" << "dick" << "cunt" << "twat" << "jism" << "jizz" << "arse" << "damn" << "fart" << "hell" << "wang" << "wank" << "gook" << "kike" << "kyke" << "spic" << "arse" << "dyke" << "cock" << "muff" << "pusy" << "butt" << "crap" << "poop" << "slut" << "dumb" << "snot" << "boob" << "dead" << "anus" << "clit" << "homo" << "poon" << "tard" << "kunt" << "tity" << "tit" << "ass" << "dic" << "dik" << "fuk" << "kkk";
    bool done = false;

    C1 = numbers.at( QRandomGenerator::global()->bounded(10) );
    C2 = numbers.at( QRandomGenerator::global()->bounded(10) );
    C3 = numbers.at( QRandomGenerator::global()->bounded(10) );
    C4 = numbers.at( QRandomGenerator::global()->bounded(10) );

    do {
        C5 = letters.at( QRandomGenerator::global()->bounded(26) );
        C6 = letters.at( QRandomGenerator::global()->bounded(26) );
        C7 = letters.at( QRandomGenerator::global()->bounded(26) );

        if (numletters == 4)
            C8 = letters.at( QRandomGenerator::global()->bounded(26) );

        QString str;
        if (numletters == 4)
            str = QString("%1%2%3%4").arg(C5).arg(C6).arg(C7).arg(C8);
        else
            str = QString("%1%2%3").arg(C5).arg(C6).arg(C7);
        if (!badarray.contains(str,Qt::CaseInsensitive))
            done = true;
    }
    while (!done);

    if (numletters == 4)
        newID = QString("%1%2%3%4%5%6%7%8%9").arg(prefix).arg(C1).arg(C2).arg(C3).arg(C4).arg(C5).arg(C6).arg(C7).arg(C8);
    else
        newID = QString("%1%2%3%4%5%6%7%8").arg(prefix).arg(C1).arg(C2).arg(C3).arg(C4).arg(C5).arg(C6).arg(C7);

    return newID.trimmed();
}


/* ---------------------------------------------------------- */
/* --------- ValidNiDBModality ------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Check if a specified modality is valid in NiDB, meannig this modality has an existing <modality>_series table
 * @param m Modality to check
 * @return true if valid, false otherwise
 */
bool nidb::isValidNiDBModality(QString m) {
    m = m.toLower();

    /* the modality becomes part of a table name, which can't be bound, so only allow simple identifiers */
    static const QRegularExpression re("^[a-z0-9]+$");
    if (!re.match(m).hasMatch())
        return false;

    QSqlQuery q;
    q.prepare("select table_name from information_schema.tables where table_schema = database() and table_name = :table");
    q.bindValue(":table", m + "_series");
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    return (q.size() > 0);
}


/* ---------------------------------------------------------- */
/* --------- SubmitClusterJob ------------------------------- */
/* ---------------------------------------------------------- */
/* --------- ValidateClusterSSHArgs ------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check the values SubmitClusterJob() and CancelClusterJob() put on the ssh command line. ssh joins
 * the remote command's arguments and the remote shell parses them again, so quoting alone isn't enough: the
 * host, usernames and queue are limited to the characters they need (the same rules as
 * ValidatePipelineClusterFields() in functions.php). None may start with '-', so they can't be read as options
 * @param submitHost Submit hostname (required)
 * @param submitUser Submit host username (may be blank)
 * @param clusterUser Cluster username (may be blank)
 * @param clusterQueue Queue list (may be blank)
 * @return Empty string if all are valid, otherwise an error message
 */
static QString ValidateClusterSSHArgs(QString submitHost, QString submitUser, QString clusterUser, QString clusterQueue) {
    static const QRegularExpression hostRE("^[A-Za-z0-9][A-Za-z0-9.\\-]*$");
    static const QRegularExpression userRE("^[A-Za-z0-9_][A-Za-z0-9_.\\-]*$");
    /* the queue is shell-quoted on the command line, so it may contain SGE wildcard syntax (*, ?, [], !) */
    static const QRegularExpression queueRE("^[A-Za-z0-9_*?\\[!][A-Za-z0-9_.,@*?\\[\\]!\\-]*$");

    if ((submitHost == "") || (submitHost.length() > 255) || !hostRE.match(submitHost).hasMatch())
        return "Invalid cluster submit host [" + submitHost + "]";
    if ((submitUser != "") && ((submitUser.length() > 64) || !userRE.match(submitUser).hasMatch()))
        return "Invalid cluster submit host username [" + submitUser + "]";
    if ((clusterUser != "") && ((clusterUser.length() > 64) || !userRE.match(clusterUser).hasMatch()))
        return "Invalid cluster username [" + clusterUser + "]";
    if ((clusterQueue != "") && ((clusterQueue.length() > 1024) || !queueRE.match(clusterQueue).hasMatch()))
        return "Invalid cluster queue [" + clusterQueue + "]";
    return "";
}


/* ---------------------------------------------------------- */
/* --------- RemoteShellArg --------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Quote a value for a command that ssh runs through the remote shell: quoted once for the remote shell,
 * and that result quoted again for the local shell, so it arrives at the remote command as a single argument
 * @param s The value
 * @return The double-quoted value
 */
static QString RemoteShellArg(QString s) {
    return ShellQuote(ShellQuote(s));
}


/* ---------------------------------------------------------- */
/**
 * @brief Submit a pipeline analysis job to a cluster
 * @param jobFilePath Path to the job file
 * @param clusterType either 'sge' or 'slurm'
 * @param submitHost Hostname to which the job will be sumitted
 * @param submitUser Username to login to the host to submit a job. User must be able to passwordless-ly ssh into the host
 * @param qsub path to the qsub executable
 * @param clusterUser Username to run the job on the cluster
 * @param clusterQueue Queue under which to run the job on the cluster
 * @param msg Any messages generated during submission
 * @param jobid The jobid of the submitted job
 * @param result Message from the command line after submitting a job
 * @return true if successfully submitted, false otherwise
 */
bool nidb::SubmitClusterJob(QString jobFilePath, QString clusterType, QString submitHost, QString submitUser, QString qsub, QString clusterUser, QString clusterQueue, QString &msg, int &jobid, QString &result) {
    clusterType = clusterType.toLower();

    /* submitHost = cfg['clustersubmithost']
     * submitUser = cfg['clustersubmituser']
     * clusterUser = cfg['clusteruser']
     */

    if (submitHost == "")
        submitHost = cfg["clustersubmithost"];
    if (submitUser == "")
        submitUser = cfg["clustersubmituser"];
    if (clusterUser == "")
        clusterUser = cfg["clusteruser"];

    /* qsub wants a single comma-separated queue list, so drop any spaces around the commas ("all.q, long.q") */
    clusterQueue = clusterQueue.trimmed().replace(QRegularExpression("\\s*,\\s*"), ",");

    /* these values go on a shell command line (see ValidateClusterSSHArgs()) */
    jobid = -1;
    result = "";
    QString err = ValidateClusterSSHArgs(submitHost, submitUser, clusterUser, clusterQueue);
    if (err != "") {
        msg = err;
        return false;
    }

    QString systemstring;
    if (clusterType == "slurm")
        systemstring = QString("ssh %1@%2 sbatch %3").arg(submitUser).arg(submitHost).arg(RemoteShellArg(jobFilePath));
    else
        /* submit the job to the cluster. Command will be in the format:
         * ssh <submithost> qsub -u <username> -q <queuelist> '/full/path/to/sge.job' */
        systemstring = QString("ssh %1 %2 -u %3 -q %4 %5").arg(submitHost).arg(RemoteShellArg(qsub)).arg(clusterUser).arg(RemoteShellArg(clusterQueue)).arg(RemoteShellArg(jobFilePath));

    /* SystemCommand() only captures stdout, and qsub/sbatch/ssh report errors on stderr */
    systemstring += " 2>&1";

    result = SystemCommand(systemstring,false).trimmed();

    /* get the jobid */
    jobid = -1;
    QStringList parts = result.split(" ");
    if (clusterType == "slurm") {
        // Submitted batch job nnnnn
        if (parts.size() >= 4)
            jobid = parts[3].toInt();
    }
    else {
        if (parts.size() >= 3)
            jobid = parts[2].toInt();
    }

    /* check the return message from qsub */
    if (result.contains("invalid option", Qt::CaseInsensitive)) {
        msg = "Invalid qsub option";
        return false;
    }
    else if (result.contains("permission denied, please try again", Qt::CaseInsensitive)) {
        msg = "SSH passwordless submission failure";
        return false;
    }
    else if (result.contains("directive error", Qt::CaseInsensitive)) {
        msg = "Invalid qsub directive";
        return false;
    }
    else if (result.contains("cannot connect to server", Qt::CaseInsensitive)) {
        msg = "Invalid qsub hostname (" + submitHost + ")";
        return false;
    }
    else if (result.contains("unknown queue", Qt::CaseInsensitive)) {
        msg = "Invalid queue (" + clusterQueue + ")";
        return false;
    }
    else if (result.contains("queue is not enabled", Qt::CaseInsensitive)) {
        msg = "Queue (" + clusterQueue + ") is not enabled";
        return false;
    }
    else if (result.contains("job exceeds queue resource limits", Qt::CaseInsensitive)) {
        msg = "Job exceeds resource limits";
        return false;
    }
    else if (result.contains("unable to read script file", Qt::CaseInsensitive)) {
        msg = "Error reading job submission file";
        return false;
    }
    else if ((clusterType == "slurm") && (result.contains("submitted batch job", Qt::CaseInsensitive)) && (jobid > 0)) {
        msg = "slurm job submitted successfully";
        return true;
    }

    /* anything else without a valid jobid is a failure (empty output, ssh errors, qsub not found, etc) */
    if (jobid <= 0) {
        msg = "Unable to get jobid from cluster submission output [" + result + "]";
        return false;
    }

    msg = "Cluster job submitted successfully [" + result + "]";

    return true;
}



/* ---------------------------------------------------------- */
/* --------- CancelClusterJob ------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Cancel a cluster job, through the same submit host SubmitClusterJob() uses: scancel for slurm, qdel for SGE
 * @param clusterType either 'sge' or 'slurm'
 * @param submitHost Hostname the job was submitted through. cfg['clustersubmithost'] if blank
 * @param submitUser Username to login to the host (slurm). cfg['clustersubmituser'] if blank
 * @param qsub path to the qsub executable. qdel is taken from the same directory
 * @param jobid The job to cancel
 * @param msg Any messages generated
 * @param result Output from the cancel command
 * @return true if the job was canceled, or no longer exists on the cluster (it already finished, or never started)
 */
bool nidb::CancelClusterJob(QString clusterType, QString submitHost, QString submitUser, QString qsub, int jobid, QString &msg, QString &result) {
    clusterType = clusterType.toLower();

    if (jobid < 1) {
        msg = QString("Invalid job ID [%1]").arg(jobid);
        return false;
    }
    if (submitHost == "")
        submitHost = cfg["clustersubmithost"];
    if (submitUser == "")
        submitUser = cfg["clustersubmituser"];

    /* these values go on a shell command line (see ValidateClusterSSHArgs()) */
    result = "";
    QString err = ValidateClusterSSHArgs(submitHost, submitUser, "", "");
    if (err != "") {
        msg = err;
        return false;
    }

    QString systemstring;
    if (clusterType == "slurm")
        systemstring = QString("ssh %1@%2 scancel %3").arg(submitUser).arg(submitHost).arg(jobid);
    else {
        /* ssh <submithost> qdel <jobid>, with qdel next to qsub if qsub is a full path */
        QString qdel = "qdel";
        if (qsub.contains("/"))
            qdel = QFileInfo(qsub).path() + "/qdel";
        systemstring = QString("ssh %1 %2 %3").arg(submitHost).arg(RemoteShellArg(qdel)).arg(jobid);
    }

    /* SystemCommand() doesn't return the exit code, so it's echoed. ssh exits with the remote command's code, or 255 */
    systemstring += " 2>&1; echo \"NIDBEXIT=$?\"";
    QString output = SystemCommand(systemstring, false).trimmed();

    int exitcode = -1;
    QRegularExpressionMatch m = QRegularExpression("NIDBEXIT=(\\d+)\\s*$").match(output);
    if (m.hasMatch())
        exitcode = m.captured(1).toInt();
    result = output.left(output.lastIndexOf("NIDBEXIT=")).trimmed();

    if (exitcode == 0) {
        msg = QString("Canceled cluster job [%1] [%2]").arg(jobid).arg(result);
        return true;
    }

    /* the scheduler no longer knows the job: it already finished, or never started */
    if (result.contains("does not exist", Qt::CaseInsensitive) || result.contains("invalid job id", Qt::CaseInsensitive) || result.contains("already completing or completed", Qt::CaseInsensitive)) {
        msg = QString("Cluster job [%1] is no longer running [%2]").arg(jobid).arg(result);
        return true;
    }

    msg = QString("Unable to cancel cluster job [%1]. Exit code [%2], output [%3]").arg(jobid).arg(exitcode).arg(result);
    return false;
}


/* ---------------------------------------------------------- */
/* --------- GetSQLComparison ------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Validate and parse a comparison string like <=5 into a pair of tokens (comparison, number) for later use in a SQL statement. The string passed into this function was likely input by a user, and must be validated before including in a SQL statement
 * @param c The comparison string
 * @param comp The comparison (<=, >=, <, >, ~, =)
 * @param num The number
 * @return true if successfully parsed, false otherwise
 */
bool nidb::GetSQLComparison(QString c, QString &comp, int &num) {

    /* remove whitespace */
//	static const QRegularExpression whiteSpaceRE("\\s*");
    c.remove(QRegularExpression("\\s+"));

    /* check if there is anything to format */
    if (c == "")
        return false;

    comp = "";
    num = 0;
    bool ok;
    if (c.left(2) == "<=") {
        comp = "<=";
        num = c.mid(2).toInt(&ok);
        if (!ok) return false;
    }
    else if (c.left(2) == ">=") {
        comp = ">=";
        num = c.mid(2).toInt(&ok);
        if (!ok) return false;
    }
    else if (c.left(1) == "<") {
        comp = "<";
        num = c.mid(1).toInt(&ok);
        if (!ok) return false;
    }
    else if (c.left(1) == ">") {
        comp = ">";
        num = c.mid(1).toInt(&ok);
        if (!ok) return false;
    }
    else if (c.left(1) == "~") {
        comp = "<>";
        num = c.mid(1).toInt(&ok);
        if (!ok) return false;
    }
    else if (c.left(1) == "=") { /* someone will inevitably put unspecified format in there */
        comp = "=";
        num = c.mid(1).toInt(&ok);
        if (!ok) return false;
    }
    else {
        num = c.toInt(&ok);
        if (ok)
            comp = "=";
        else
            return false;
    }

    return true;
}


/* ---------------------------------------------------------- */
/* --------- IsRunningFromCluster --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief nidb::IsRunningFromCluster
 * @return true if this instance if running from the cluster, false otherwise
 */
bool nidb::IsRunningFromCluster() {
    return runningFromCluster;
}


/* ---------------------------------------------------------- */
/* --------- GetGroupListing -------------------------------- */
/* ---------------------------------------------------------- */
QString nidb::GetGroupListing(int groupid) {
    QString s;

    QSqlQuery q;
    QString groupType;
    QString groupName;
    q.prepare("select * from groups where group_id = :groupid");
    q.bindValue(":groupid", groupid);
    SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        groupType = q.value("group_type").toString();
        groupName = q.value("group_name").toString();
    }

    s = "Group [" + groupName + "]  type [" + groupType + "] contains [";

    if (groupType == "subject") {
        q.prepare("select b.uid, b.subject_id from group_data a left join subjects b on a.data_id = b.subject_id where a.group_id = :groupid");
        q.bindValue(":groupid", groupid);
        SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            while (q.next()) {
                int subjectid = q.value("subject_id").toInt();
                QString uid = q.value("uid").toString().replace('\u0000', "");
                s += QString("%1, ").arg(uid).arg(subjectid);
            }
        }
    }

    if (groupType == "study") {
        q.prepare("select b.study_id, b.study_num, d.uid, d.subject_id from group_data a left join studies b on a.data_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.group_id = :groupid group by d.uid order by d.uid,b.study_num");
        q.bindValue(":groupid", groupid);
        SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            while (q.next()) {
                int studynum = q.value("study_num").toInt();
                QString uid = q.value("uid").toString().replace('\u0000', "");
                s += QString("%1%2, ").arg(uid).arg(studynum);
            }
        }
    }

    return s;
}


/* ---------------------------------------------------------- */
/* --------- SetExportSeriesStatus -------------------------- */
/* ---------------------------------------------------------- */
bool nidb::SetExportSeriesStatus(qint64 exportseriesid, qint64 exportid, qint64 seriesid, QString modality, QString status, QString msg) {

    /* get the export series ID by exportID and modality if the exportseriesid is blank */
    if (exportseriesid == -1) {
        QSqlQuery q;
        q.prepare("select exportseries_id from exportseries where export_id = :exportid and series_id = :seriesid and modality = :modality");
        q.bindValue(":exportid", exportid);
        q.bindValue(":seriesid", seriesid);
        q.bindValue(":modality", modality);
        SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            q.first();
            exportseriesid = q.value("exportseries_id").toLongLong();
        }
    }

    if (((status == "pending") || (status == "deleting") || (status == "complete") || (status == "error") || (status == "processing") || (status == "cancelled") || (status == "canceled")) && (exportseriesid > 0)) {
        if (msg.trimmed() == "") {
            QSqlQuery q;
            q.prepare("update exportseries set status = :status where exportseries_id = :id");
            q.bindValue(":id", exportseriesid);
            q.bindValue(":status", status);
            SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        }
        else {
            QSqlQuery q;
            q.prepare("update exportseries set status = :status, statusmessage = :msg where exportseries_id = :id");
            q.bindValue(":id", exportseriesid);
            q.bindValue(":msg", msg);
            q.bindValue(":status", status);
            SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        }
        return true;
    }
    else {
        return false;
    }
}


/* ---------------------------------------------------------- */
/* --------- GetSubjectStudySeriesMapString ----------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Debugging function to convert a triple nested QMap into a formatted string
 * @param data The triple nested QMap structure
 * @return The formatted string
 */
QString nidb::GetSubjectStudySeriesMapString(const QMap<QString, QMap<int, QMap<int, QMap<QString, QString>>>> &data)
{
    QString output;
    QTextStream stream(&output);

    for (auto it1 = data.constBegin(); it1 != data.constEnd(); ++it1)
    {
        stream << it1.key() << ":\n";

        const auto &level2 = it1.value();
        for (auto it2 = level2.constBegin(); it2 != level2.constEnd(); ++it2)
        {
            stream << "  [" << it2.key() << "]\n";

            const auto &level3 = it2.value();
            for (auto it3 = level3.constBegin(); it3 != level3.constEnd(); ++it3)
            {
                stream << "    [" << it3.key() << "]\n";

                const auto &level4 = it3.value();
                for (auto it4 = level4.constBegin(); it4 != level4.constEnd(); ++it4)
                {
                    stream << "      " << it4.key() << " = " << it4.value() << "\n";
                }
            }
        }
    }

    return output;
}
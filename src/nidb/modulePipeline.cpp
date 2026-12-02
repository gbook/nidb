/* ------------------------------------------------------------------------------
  NIDB modulePipeline.cpp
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

#include "modulePipeline.h"
#include <QSqlQuery>
#include <QJsonObject>
#include <QRegularExpression>


/* ---------------------------------------------------------- */
/* --------- modulePipeline --------------------------------- */
/* ---------------------------------------------------------- */
modulePipeline::modulePipeline()
{

}

/* ---------------------------------------------------------- */
/* --------- modulePipeline --------------------------------- */
/* ---------------------------------------------------------- */
modulePipeline::modulePipeline(nidb *a)
{
    n = a;
    img = std::make_unique<imageIO>(n);
}


/* ---------------------------------------------------------- */
/* --------- ~modulePipeline -------------------------------- */
/* ---------------------------------------------------------- */
modulePipeline::~modulePipeline()
{

}


/* ---------------------------------------------------------- */
/* --------- Run -------------------------------------------- */
/* ---------------------------------------------------------- */
int modulePipeline::Run() {
    n->Log("Starting the pipeline module...");

    runTimer.start();

    int numchecked = 0;
    bool jobsWereSubmitted = false;
    int totalSubmitted = 0;
    QSqlQuery q;
    QString m; /* for creating messages for logging */

    /* update the start time */
    SetPipelineProcessStatus("started",0,0);

    /* clear old pipeline_history entries */
    ClearPipelineHistory();

    /* get list of pipelines that are not currently running, sorted by the longest since last run
       we're only going to run 1 pipeline per instance of this module */
    q.prepare("select pipeline_id from pipelines where pipeline_status <> 'running' and (pipeline_enabled = 1 or pipeline_testing = 1) order by pipeline_laststart asc");
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    int numPipelines = q.size();
    if (numPipelines < 1) {
        n->Log("No pipelines need to be run. Exiting module.");
        SetPipelineProcessStatus("complete",0,0);
        return false;
    }
    else {
        n->Log(QString("Found %1 active pipelines").arg(numPipelines));
    }

    /* get the list of pipelines to be run */
    int i = 0;
    while (q.next()) {

        i++;
        double percent = (static_cast<double>(i)/static_cast<double>(numPipelines))*100.0;

        n->ModuleRunningCheckIn();

        int pipelineid = q.value("pipeline_id").toInt();

        qint64 runnum = 0;
        /* check if the pipeline is valid */
        pipeline p(n);
        p.searchPipelineRowID = pipelineid;
        p.Load();
        if (!p.isValid()) {
            m = n->Log(QString("Error starting pipeline [%1]. Pipeline was not valid [" + p.msg + "]").arg(p.name), __FUNCTION__);
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineStarted", m);
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineFinished", "Pipeline stopped prematurely due to error");
            continue;
        }
        else if (!p.HasSafeName()) {
            m = n->Log(QString("Error starting pipeline [%1]. The pipeline name may only contain letters, numbers, underscores and dashes. Copy the pipeline to a new name").arg(p.name), __FUNCTION__);
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineStarted", m);
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineFinished", "Pipeline stopped prematurely due to error");
            continue;
        }
        else {
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineStarted", QString("Pipeline '%1' started").arg(p.name));
        }

        /* get analysis directory root */
        QString analysisdir;
        analysisdir = GetAnalysisLocalPath(p.dirStructure);

        n->Log(QString("===== [%1%] Working on %2 (Submits to cluster %3@%4 queue %5 through host %6@%7 =====").arg(percent, 0, 'f', 1).arg(p.name).arg(p.clusterUser).arg(p.clusterType).arg(p.clusterQueue).arg(p.clusterSubmitHostUser).arg(p.clusterSubmitHost));

        SetPipelineProcessStatus("running",pipelineid,0);

        /* mark the pipeline as having been checked */
        QSqlQuery q2;
        q2.prepare("update pipelines set pipeline_lastcheck = now() where pipeline_id = :pid");
        q2.bindValue(":pid", pipelineid);
        n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);

        /* check if the pipeline's queue is valid */
        if (p.clusterQueue == "") {
            m = n->Log(QString("[%1] No queue specified").arg(p.name), __FUNCTION__);
            RecordPipelineEvent(pipelineid, runnum, -1, "errorNoQueue", m);
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineFinished", "Pipeline stopped prematurely due to error");
            SetPipelineStopped(pipelineid, m);
            continue;
        }

        /* check if the submit host is valid */
        if (p.clusterSubmitHost == "") {
            m = n->Log(QString("[%1] No submit host specified").arg(p.name), __FUNCTION__);
            RecordPipelineEvent(pipelineid, runnum, -1, "errorNoSubmitHost", m);
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineFinished", "Pipeline stopped prematurely due to error");
            SetPipelineStopped(pipelineid, m);
            continue;
        }

        /* check if there is enough space on the target drive */
        QStorageInfo storage = QStorageInfo(analysisdir);
        double percentFree = (static_cast<double>(storage.bytesAvailable())/static_cast<double>(storage.bytesTotal()))*100.0;
        if (percentFree < 1.0) {
            m = n->Log(QString("[%1] Less than 1% free space on target disk").arg(p.name), __FUNCTION__);
            RecordPipelineEvent(pipelineid, runnum, -1, "errorNotEnoughSpace", m);
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineFinished", "Pipeline stopped prematurely due to error");
            SetPipelineStopped(pipelineid, m);
            continue;
        }

        /* check if the pipeline is running, if so, go on to the next one */
        QString status = GetPipelineStatus(pipelineid);
        if (status == "running") {
            n->Log(QString("[%1] pipeline is already running").arg(p.name), __FUNCTION__);
            continue;
        }

        /* update the pipeline status */
        SetPipelineRunning(pipelineid, "Submitting jobs");

        /* get the data steps */
        QList<dataDefinitionStep> dataSteps;
        if (p.level != 0) {
            if ((p.level == 1) || ((p.level == 2) && (p.parentIDs.size() < 1))) {
                dataSteps = GetPipelineDataDef(pipelineid, p.version);

                /* if there is no data definition and no dependency */
                if ((dataSteps.size() < 1) && (p.parentIDs.size() < 1)) {
                    m = n->Log(QString("[%1] pipeline has no data items. Skipping pipeline.").arg(p.name), __FUNCTION__);
                    RecordPipelineEvent(pipelineid, runnum, -1, "errorNoDataSteps", m);
                    RecordPipelineEvent(pipelineid, runnum, -1, "pipelineFinished", "Pipeline stopped prematurely due to error");
                    SetPipelineStopped(pipelineid, m);
                    continue;
                }
                else
                    RecordPipelineEvent(pipelineid, runnum, -1, "getDataSteps", QString("Pipeline contains %1 data items").arg(dataSteps.size()));
            }
        }

        /* get the pipeline steps (the script) */
        QList<pipelineStep> steps = GetPipelineSteps(pipelineid, p.version);
        if (steps.size() < 1) {
            m = n->Log(QString("[%1] Pipeline has no script commands. Skipping pipeline.").arg(p.name), __FUNCTION__);
            RecordPipelineEvent(pipelineid, runnum, -1, "errorNoPipelineSteps", m);
            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineFinished", "Pipeline stopped prematurely due to error");
            SetPipelineStopped(pipelineid, m);
            continue;
        }
        else
            RecordPipelineEvent(pipelineid, runnum, -1, "getPipelineSteps", QString("Pipeline contains %1 script commands").arg(steps.size()));

        /* ------------------------------ level 0 ----------------------------- */
        /* Level 0 is not maintained - ignore this section                      */
        /* -------------------------------------------------------------------- */
        if (p.level == 0) {
            SetPipelineStopped(pipelineid, "Pipeline module stopped. Level 0 pipelines have been deprecated.");
            SetPipelineProcessStatus("complete",0,0);
            continue;

            /* check if this module should be running now or not */
            if (!n->ModuleCheckIfActive()) {
                n->Log(QString("[%1] Module disabled. Exiting").arg(p.name), __FUNCTION__);
                SetPipelineStopped(pipelineid, "Pipeline module disabled while running. Stopping.");
                SetPipelineProcessStatus("complete",0,0);
                return 1;
            }

            /* only 1 analysis should ever be run with the oneshot level, so if 1 already exists, regardless of state or pipeline version, then
               leave this function without running the analysis */
            q2.prepare("select * from analysis where pipeline_id = :pid");
            q2.bindValue(":pid", pipelineid);
            n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
            if (q2.size() > 0) {
                m = n->Log(QString("[%1] An analysis already exists for this one-shot level pipeline, exiting").arg(p.name), __FUNCTION__);
                SetPipelineStopped(pipelineid, m);
                continue;
            }

            /* create the analysis path */
            QString analysispath = QString("%1/%2").arg(p.pipelineRootDir).arg(p.name);
            n->Log(QString("[%1] Creating path [" + analysispath + "/pipeline]").arg(p.name), __FUNCTION__);
            if (!MakePath(analysispath + "/pipeline", m)) {
                n->Log(QString("[%1] Error: unable to create directory [" + analysispath + "/pipeline] - A").arg(p.name), __FUNCTION__);
                //UpdateAnalysisStatus(analysisid, "error", "Unable to create directory [" + analysispath + "/pipeline]", 0, -1, "", "", false, true, -1, -1);
                continue;
            }
            else
                n->Debug(QString("[%1] Created directory [" + analysispath + "/pipeline] - A").arg(p.name));

            /* this file will record any events during setup */
            QString setupLogFile = "/mount" + analysispath + "/pipeline/analysisSetup.log";
            AppendCustomLog(setupLogFile, "Beginning recording");
            n->Log(QString("[%1] Should have created this analysis setup log [" + setupLogFile + "]").arg(p.name), __FUNCTION__);

            /* insert a temporary row, to be updated later, in the analysis table as a placeholder
             * so that no other processes end up running it */
            q2.prepare("insert into analysis (pipeline_id, pipeline_version, pipeline_dependency, study_id, analysis_status, analysis_startdate, analysis_isbad) values (:pid, :version,'','','processing',now(),0)");
            q2.bindValue(":pid", pipelineid);
            q2.bindValue(":version", p.version);
            n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
            qint64 analysisRowID = q2.lastInsertId().toLongLong();
            if (analysisRowID < 0)
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateAnalysis, LogStatus::error, 0, "","");
            else
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateAnalysis, LogStatus::success, 0, QString("rowID %1").arg(analysisRowID),"");

            /* create the cluster job file */
            QString jobFilePath = analysispath + "/sge.job";
            if (CreateClusterJobFile(jobFilePath, p, analysisRowID, "UID", 0, analysispath, "", steps, false)) {
                n->Log(QString("[%1] Created sge job submit file [" + jobFilePath + "]").arg(p.name), __FUNCTION__);
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateAnalysis, LogStatus::success, 0, "","");
            }
            else {
                n->Log(QString("[%1] Error: unable to create sge job submit file [" + jobFilePath + "]").arg(p.name), __FUNCTION__);
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateAnalysis, LogStatus::error, 0, QString("Unable to create job submit file [" + jobFilePath + "]"), "");
                continue;
            }

            SystemCommand("chmod -Rf 777 " + ShellQuote(analysispath), false);

            /* submit the cluster job file */
            QString qm, qresult;
            int jobid(-1);
            if (n->SubmitClusterJob(jobFilePath, p.clusterType, p.clusterSubmitHost, p.clusterSubmitHostUser, n->cfg["qsubpath"], p.clusterUser, p.clusterQueue, qm, jobid, qresult)) {
                n->Log(QString("[%1] Successfully submitted job to cluster [" + qresult + "]").arg(p.name), __FUNCTION__);
                UpdateAnalysisStatus(analysisRowID, "submitted", "Submitted to [" + p.clusterQueue + "]", jobid, -1, "", false, true, 0, 0);
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupSubmitToCluster, LogStatus::success, 0, "","");
            }
            else {
                n->Log(QString("[%1] Error submitting job to cluster [" + qresult + "]").arg(p.name), __FUNCTION__);
                UpdateAnalysisStatus(analysisRowID, "error", "Submit error [" + qresult + "]", 0, -1, "", false, true, 0, 0);
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupSubmitToCluster, LogStatus::error, 0, QString("Error submitting job to cluster [" + qresult + "]"), "");
            }
            //n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);

            jobsWereSubmitted = true;
        }
        // ================================= LEVEL 1 =================================
        else if (p.level == 1) {

            QString pipelinedirectory;

            /* fix the directory if its not the default or blank */
            if (p.directory == "")
                pipelinedirectory = analysisdir;
            else
                pipelinedirectory = n->cfg["mountdir"] + p.directory;

            /* if there are multiple dependencies, we'll need to loop through all of them separately
             * NOPE... we don't allow multiple dependencies. Yet. */
            //for(int i=0; i<p.parentDependencyIDs.size(); i++) {

            int pipelinedep = -1;
            if (p.parentIDs.size() > 0)
                pipelinedep = p.parentIDs[0];

            QString modality;
            if (dataSteps.size() > 0)
                modality = dataSteps[0].searchModality;

            for (int i = 0; i < dataSteps.size(); i++) {
                if (dataSteps[i].flags.isPrimaryProtocol) {
                    modality = dataSteps[i].searchModality;
                    break;
                }
            }

            /* get the list of studies which meet the criteria for being processed through the pipeline */
            QList<int> studyids = GetStudyToDoList(pipelineid, modality, pipelinedep, p.groupIDs, p.projectIDs, runnum);

            int ii = 0;
            int numsubmitted = 0;
            foreach (int sid, studyids) {
                ii++;
                qint64 analysisRowID = -1;
                QStringList setuplog;

                SetPipelineProcessStatus("running", pipelineid, sid);

                numchecked++;

                /* get information about the study */
                study s(sid, n);
                if (!s.isValid()) {
                    n->Log("Study was not valid [" + s.msg + "]. Maybe this study was deleted after this pipeline started?");
                    //n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateAnalysis, LogStatus::error, 0, QString("Study was not valid [" + s.msg() + "]. Maybe this study was deleted after this pipeline started?"), "");
                    continue;
                }
                //else {
                //    n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupStudyPrecheck, LogStatus::success, 0, "","");
                //}

                n->Log(QString(" ---------- Working on study [%2%3] (%4 of %5) for pipeline [%1] ----------").arg(p.name).arg(s.GetUID()).arg(s.GetStudyNum()).arg(ii).arg(studyids.size()));

                /* check if the number of concurrent jobs is reached. the function also checks if this pipeline module is enabled */
                int filled;
                do {
                    filled = IsQueueFilled(pipelineid);

                    /* check if this pipeline is enabled */
                    if (!IsPipelineEnabled(pipelineid)) {
                        n->Log("Pipeline disabled. Stopping this pipeline at next iteration.", __FUNCTION__);
                        RecordPipelineEvent(pipelineid, runnum, -1, "pipelineDisabled", "Pipeline disabled");
                        SetPipelineStopped(pipelineid, "Pipeline disabled while running. Stopping at next iteration.");
                        break;
                    }

                    /* check if this module is still enabled */
                    if (!n->ModuleCheckIfActive()) {
                        n->Log("Module disabled. Exiting", __FUNCTION__);
                        RecordPipelineEvent(pipelineid, runnum, -1, "pipelineModuleDisabled", m);
                        SetPipelineStopped(pipelineid, "Pipeline module disabled while running. Stopping.");
                        SetPipelineProcessStatus("complete",0,0);
                        return 1;
                    }

                    /* otherwise check what to do, depending on how filled the queue is */
                    if (filled == 0)
                        break;

                    if (filled == 1) {
                        m = n->Log("Concurrent number of running jobs reached. Waiting 60 seconds to try again.", __FUNCTION__);
                        SetPipelineStatusMessage(pipelineid, m);
                        RecordPipelineEvent(pipelineid, runnum, -1, "maxJobsReached", m);
                        n->ModuleRunningCheckIn();
                        QThread::sleep(60); /* sleep for 15 seconds */
                    }
                    if (filled == 2) {
                        n->Log("Pipeline max concurrent jobs is not set", __FUNCTION__);
                        RecordPipelineEvent(pipelineid, runnum, -1, "errorNoMaxConcurrentJobs", "max concurrent jobs not set");
                        SetPipelineStopped(pipelineid, "Incorrect pipeline config - max concurrent jobs not set");
                        SetPipelineProcessStatus("complete",0,0);
                        return 1;
                    }
                } while (filled == 1);

                if (!IsPipelineEnabled(pipelineid)) {
                    RecordPipelineEvent(pipelineid, runnum, -1, "pipelineDisabled", "Pipeline disabled");
                    SetPipelineStopped(pipelineid, "Pipeline disabled while running. Stopping at this iteration.");
                    break;
                }

                /* get the analysis info, if an analysis already exists for this study */
                n->Log(QString("[%1] Getting analysis info for pipelineID [%2] studyID [%3] pipelineVersion [%4]").arg(p.name).arg(pipelineid).arg(sid).arg(p.version), __FUNCTION__);
                analysis a(pipelineid, sid, n);
                if (a.exists)
                    analysisRowID = a.analysisid;
                else
                    analysisRowID = -1;

                setuplog << a.msg;

                // ********************
                // only continue through this section (and submit the analysis) if
                // a) there is no existing analysis
                // b) -OR- there is an existing analysis and it needs the results rerun
                // c) -OR- there is an existing analysis and it needs a supplement run
                // ********************
                if ((a.runSupplement) || (a.rerunResults) || (analysisRowID == -1)) {
                    /* if the analysis doesn't yet exist, insert a temporary row, to be updated later, in the analysis table as a placeholder so that no other pipeline processes try to run it */
                    if (analysisRowID == -1) {
                        /* check if this analysis already exists (probably created by another instance of this program ) */
                        q2.prepare("select analysis_id from analysis where pipeline_id = :pipelineid and pipeline_version = :version and study_id = :studyid");
                        q2.bindValue(":pipelineid",pipelineid);
                        q2.bindValue(":version",p.version);
                        q2.bindValue(":studyid",sid);
                        n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
                        if (q2.size() > 0) {
                            q2.first();
                            analysisRowID = q2.value("analysis_id").toLongLong();
                            continue;
                        }
                        else {
                            q2.prepare("insert into analysis (pipeline_id, pipeline_version, pipeline_dependency, study_id, analysis_status, analysis_startdate, analysis_isbad) values (:pipelineid, :version, :pipelinedep, :studyid,'processing',now(), 0)");
                            q2.bindValue(":pipelineid",pipelineid);
                            q2.bindValue(":version",p.version);
                            q2.bindValue(":pipelinedep",pipelinedep);
                            q2.bindValue(":studyid",sid);
                            n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
                            analysisRowID = q2.lastInsertId().toLongLong();
                        }

                        n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateAnalysis, LogStatus::success, 0, QString("rowID %1").arg(analysisRowID), "");
                    }

                    QString datalog;

                    int dependencyanalysisid(0);
                    Q_UNUSED(dependencyanalysisid)
                    bool submiterror = false;

                    QString analysispath = "";
                    analysispath = GetAnalysisLocalPath(p.dirStructure, p.name, s.GetUID(), s.GetStudyNum());
                    n->Debug(QString("[%1] analysispath is [" + analysispath + "]").arg(p.name));

                    /* get the nearest study for this subject that has the dependency */
                    int studyNumNearest(0);
                    q2.prepare("select analysis_id, study_num from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id where c.subject_id = :subjectid and a.pipeline_id = :pipelinedep and a.analysis_status = 'complete' and (a.analysis_isbad <> 1 or a.analysis_isbad is null) order by abs(timestampdiff(minute, b.study_datetime, :studydatetime)) limit 1");
                    q2.bindValue(":subjectid", s.GetSubjectRowID());
                    q2.bindValue(":pipelinedep", pipelinedep);
                    q2.bindValue(":studydatetime", s.datetime.toString("yyyy-MM-dd hh:mm:ss"));
                    n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
                    if (q2.size() > 0) {
                        q2.first();
                        studyNumNearest = q2.value("study_num").toInt();
                        dependencyanalysisid = q2.value("analysis_id").toInt();
                    }
                    /* determine the dependency path */
                    QString deppath;
                    if (pipelinedep != -1) {
                        if (p.depLevel == "subject") {
                            setuplog << n->Debug(QString("[%1] Dependency is a subject level (will match dep for same subject, any study)").arg(p.name));
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDependencyCheck, LogStatus::success, 0, "Subject-level (will match dependency for any study from the same subject)","");
                        }
                        else {
                            setuplog << n->Debug(QString("[%1] Dependency is a study level (will match dep for same subject, same study)").arg(p.name));

                            /* check the dependency and see if there's anything amiss about it */
                            QString depstatus = CheckDependency(sid, pipelinedep);
                            if (depstatus != "") {
                                UpdateAnalysisStatus(analysisRowID, "OddDependencyStatus", depstatus, -1, -1, setuplog.join("\n"), false, false, -1, -1);
                                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDependencyCheck, LogStatus::error, 0, "Study-level dependency (parent pipeline) has an odd status [" + depstatus + "]","");
                                continue;
                            }
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDependencyCheck, LogStatus::success, 0, "Study-level (will match dependency for the same study from the same subject)","");
                        }
                    }
                    else {
                        n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDependencyCheck, LogStatus::neutral, 0, "No dependencies","");
                    }

                    setuplog << n->Debug(QString("[%1] This analysis path is [" + analysispath + "]").arg(p.name), __FUNCTION__);

                    int numseriesdownloaded = 0;
                    /* get the data if we are not running a supplement, and not rerunning the results */
                    if ((!a.runSupplement) && (!a.rerunResults)) {
                        if (!GetData(sid, analysispath, s.GetUID(), analysisRowID, pipelineid, pipelinedep, p.depLevel, dataSteps, numseriesdownloaded, datalog)) {
                            n->Log(QString("[%1] GetData() returned false").arg(p.name), __FUNCTION__);
                        }
                        else {
                            m = QString("Downloaded %1 series for %2%3").arg(numseriesdownloaded).arg(s.GetUID()).arg(s.GetStudyNum());
                            n->Debug(m, __FUNCTION__);
                            RecordPipelineEvent(pipelineid, runnum, -1, "analysisGetData", m);
                        }
                    }
                    UpdateAnalysisStatus(analysisRowID, "", "", -1, numseriesdownloaded, datalog, false, false, -1, -1);

                    // again check if there are any series to actually run the pipeline on...
                    // ... but its ok to run if any of the following are true
                    //     a) rerunresults is true
                    //     b) runsupplement is true
                    //     c) this pipeline is dependent on another pipeline
                    bool okToRun = false;

                    if (numseriesdownloaded > 0) {
                        okToRun = true; // there is data to download from this study
                        setuplog << n->Log(QString("[%1] Study [%2%3] has [%4] matching series downloaded. Beginning analysis.").arg(p.name).arg(s.GetUID()).arg(s.GetStudyNum()).arg(numseriesdownloaded), __FUNCTION__);
                    }
                    if (a.rerunResults) {
                        okToRun = true;
                        setuplog << n->Log(QString("[%1] Study [%2%3] set to have results rerun. Beginning analysis.").arg(p.name).arg(s.GetUID()).arg(s.GetStudyNum()), __FUNCTION__);
                    }
                    if (a.runSupplement) {
                        okToRun = true;
                        setuplog << n->Log(QString("[%1] Study [%2%3] set to have supplement run. Beginning analysis.").arg(p.name).arg(s.GetUID()).arg(s.GetStudyNum()), __FUNCTION__);
                    }
                    if ((pipelinedep != -1) && (p.depLevel == "study")) {
                        okToRun = true; // there is a parent pipeline and we're using the same study from the parent pipeline. may or may not have data to download
                        setuplog << n->Log(QString("[%1] Study [%2%3] has a study-level parent pipeline. Beginning analysis.").arg(p.name).arg(s.GetUID()).arg(s.GetStudyNum()), __FUNCTION__);
                    }

                    /* one of the above criteria has been satisfied, so its ok to run the pipeline on this study and submit the cluster */
                    if (okToRun) {
                        n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCheckIfOkToRun, LogStatus::success, 0, "","");

                        QString dependencyname;
                        /* this analysis is new and has not been written to disk before, so
                         * the directory should not yet exist */
                        if ((!a.rerunResults) && (!a.runSupplement)) {
                            if (pipelinedep != -1) {
                                setuplog << n->Log(QString("[%1] This pipeline depends on [%2]").arg(p.name).arg(pipelinedep), __FUNCTION__);
                                q2.prepare("select pipeline_name from pipelines where pipeline_id = :pipelinedep");
                                q2.bindValue(":pipelinedep", pipelinedep);
                                n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
                                if (q2.size() > 0) {
                                    q2.first();
                                    dependencyname = q2.value("pipeline_name").toString();
                                    setuplog << n->Debug(QString("[%1] Found [%2] rows for parent pipeline [%3]").arg(p.name).arg(q2.size()).arg(dependencyname));
                                }
                                else {
                                    m = QString("[%1] Parent pipeline [%2] does not exist!").arg(p.name).arg(pipelinedep);
                                    setuplog << n->Log(m, __FUNCTION__);
                                    RecordPipelineEvent(pipelineid, runnum, -1, "errorNoParentPipeline", m);
                                    SetPipelineStopped(pipelineid, m);
                                    n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDependencyCheck, LogStatus::error, 0, "Parent pipeline does not exist", "");
                                    UpdateAnalysisStatus(analysisRowID, "error", "Parent pipeline does not exist", 0,-1,"",false,false,-1,-1);
                                    break; /* leave the study loop */
                                }
                                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDependencyCheck, LogStatus::success, 0, "Parent pipeline exists", "");
                            }
                            else {
                                setuplog << n->Debug(QString("This pipeline does not depend on any pipelines [%1]").arg(pipelinedep));
                            }

                            QString analysisPipelinePath = analysispath + "/pipeline";
                            if (!MakePath(analysisPipelinePath, m)) {
                                QString errMsg = QString("Error creating directory [%1]").arg(analysisPipelinePath);
                                n->Log(errMsg, __FUNCTION__);
                                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateDirectory, LogStatus::error, 0, errMsg, "");
                                UpdateAnalysisStatus(analysisRowID, "error", errMsg, 0, -1, "", false, true, -1, -1);
                                continue;
                            }
                            else {
                                n->Log("Created directory [" + analysispath + "/pipeline] - B", __FUNCTION__);
                            }

                            n->Log(SystemCommand("chmod -Rf 777 " + ShellQuote(analysispath + "/pipeline"), false, true), __FUNCTION__);
                            if (pipelinedep != -1) {
                                if (p.depLevel == "subject") {
                                    if (p.dirStructure == "b")
                                        deppath = QString("%1/%2/%3/%4").arg(pipelinedirectory).arg(dependencyname).arg(s.GetUID()).arg(studyNumNearest);
                                    else
                                        deppath = QString("%1/%2/%3/%4").arg(pipelinedirectory).arg(s.GetUID()).arg(studyNumNearest).arg(dependencyname);
                                }
                                else {
                                    if (p.dirStructure == "b")
                                        deppath = QString("%1/%2/%3/%4").arg(pipelinedirectory).arg(dependencyname).arg(s.GetUID()).arg(s.GetStudyNum());
                                    else
                                        deppath = QString("%1/%2/%3/%4").arg(pipelinedirectory).arg(s.GetUID()).arg(s.GetStudyNum()).arg(dependencyname);
                                }

                                setuplog << n->Log("Dependency path is [" + deppath + "]", __FUNCTION__);

                                QString fulldeppath = deppath;
                                QDir d(fulldeppath);
                                if (d.exists())
                                    setuplog << n->Debug("Full path to parent pipeline [" + fulldeppath + "] exists");
                                else
                                    setuplog << n->Log("Full path to parent pipeline [" + fulldeppath + "] does NOT exist", __FUNCTION__);

                                setuplog << n->Log(QString("This is a level [%1] pipeline. deplinktype [%2] depdir [%3]").arg(p.level).arg(p.depLinkType).arg(p.depDir), __FUNCTION__);

                                n->InsertAnalysisEvent(analysisRowID, pipelineid, p.version, sid, "analysismessage", "success", QString("Parent pipeline (dependency) will be copied to directory [%1] using method [%2]").arg(p.depDir).arg(p.depLinkType));

                                /* copy any parent pipelines */
                                QString systemstring;
                                if (p.depLinkType == "hardlink") systemstring = "time cp -aulL "; /* L added to allow copying of softlinks */
                                else if (p.depLinkType == "softlink") systemstring = "time cp -aus ";
                                else if (p.depLinkType == "regularcopy") systemstring = "time cp -au ";
                                if (p.depDir == "subdir") {
                                    systemstring += ShellQuote(deppath) + " " + ShellQuote(analysispath) + "/";
                                    setuplog << n->Log("Parent pipeline will be copied to a subdir [" + systemstring + "]", __FUNCTION__);
                                }
                                else {
                                    systemstring += ShellQuote(deppath) + "/* " + ShellQuote(analysispath) + "/";
                                    setuplog << n->Log("Parent pipeline will be copied to the root dir [" + systemstring + "] ", __FUNCTION__);
                                }
                                setuplog << n->Log(SystemCommand(systemstring), __FUNCTION__);

                                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDependencyCopy, LogStatus::success, 0, "Parent pipeline copied by running [" + systemstring + "]", "");

                                /* delete any log files and job files that came with the dependency */
                                setuplog << n->Log(SystemCommand(QString("rm --preserve-root %1/pipeline/* %1/origfiles.log %1/sge.job %1/slurm.job").arg(ShellQuote(analysispath))), __FUNCTION__);

                                /* make sure the whole tree is writeable */
                                setuplog << n->Log(SystemCommand("chmod -Rf 777 " + ShellQuote(analysispath), true, true), __FUNCTION__);
                            }
                            else {
                                setuplog << n->Log("This pipeline is not dependent on another pipeline", __FUNCTION__);
                                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDependencyCopy, LogStatus::neutral, 0, "No dependencies", "");
                            }

                            /* this file will record any events during setup */
                            QString setupLogFile = analysispath + "/pipeline/analysisSetup.log";

                            /* now safe to write out the setuplog */
                            AppendCustomLog(setupLogFile, setuplog.join("\n"));
                            n->Debug("Should have created this analysis setup log [" + setupLogFile + "]");

                            /* however, if the setupLogFile does not exist, something is not writeable, and that is not good */
                            if (!QFile::exists(setupLogFile)) {
                                setuplog << n->Log("setupLogFile [" + setupLogFile + "] does not exist.", __FUNCTION__);
                            }
                        }
                        /* "realanalysispath" is now --> "clusteranalysispath" */
                        QString clusteranalysispath = analysispath;
                        /* strip only "/mount", keeping the leading slash so the path stays absolute */
                        if (clusteranalysispath.startsWith("/mount/"))
                            clusteranalysispath.remove(0,6);

                        /* create the cluster job file */
                        QString localJobFilePath;
                        QString clusterJobFilePath;
                        QString jobFilename;
                        if (a.rerunResults)
                            jobFilename = p.clusterType + "rerunresults.job";
                        else if (a.runSupplement)
                            jobFilename = p.clusterType + "-supplement.job";
                        else
                            jobFilename = p.clusterType + ".job";
                        localJobFilePath = analysispath + "/" + jobFilename;
                        clusterJobFilePath = clusteranalysispath + "/" + jobFilename;

                        if (CreateClusterJobFile(localJobFilePath, p, analysisRowID, s.GetUID(), s.GetStudyNum(), clusteranalysispath, s.datetime.toString("yyyy-MM-dd hh:mm:ss"), steps, a.runSupplement)) {
                            n->Debug("Created (local path) " + p.clusterType + " job submit file [" + localJobFilePath + "]");
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupWriteJobScript, LogStatus::success, 0, "", "");
                        }
                        else {
                            UpdateAnalysisStatus(analysisRowID, "error", "Error creating cluster job file", 0, -1, "", false, true, -1, -1);
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupWriteJobScript, LogStatus::error, 0, "Error writing cluster job file [" + localJobFilePath + "]", "");
                            continue;
                        }

                        SystemCommand("chmod -Rf 777 " + ShellQuote(analysispath), true, true);

                        /* the analysis may have been cancelled from the website while its data was being copied
                           (moduleFileIO::CancelAnalysis marks it 'cancelled' when it has no job yet). If so, don't submit it */
                        {
                            QSqlQuery qc;
                            qc.prepare("select analysis_status from analysis where analysis_id = :analysisid");
                            qc.bindValue(":analysisid", analysisRowID);
                            n->SQLQuery(qc, __FUNCTION__, __FILE__, __LINE__);
                            if (qc.first() && (qc.value("analysis_status").toString() == "cancelled")) {
                                m = QString("Analysis [%1] for %2%3 was cancelled while it was being set up. Not submitting it to the cluster").arg(analysisRowID).arg(s.GetUID()).arg(s.GetStudyNum());
                                n->Log(m, __FUNCTION__);
                                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupSubmitToCluster, LogStatus::warning, 0, "Cancelled by user before it was submitted", "");
                                RecordPipelineEvent(pipelineid, runnum, -1, "analysisCancelled", m);
                                continue;
                            }
                        }

                        /* submit the cluster job file */
                        QString qm, qresult;
                        int jobid(-1);
                        if (n->SubmitClusterJob(clusterJobFilePath, p.clusterType, p.clusterSubmitHost, p.clusterSubmitHostUser, n->cfg["qsubpath"], p.clusterUser, p.clusterQueue, qm, jobid, qresult)) {
                            m = QString("Successfully submitted job %1 to %2 cluster. analysisRowID %3").arg(jobid).arg(p.clusterType).arg(analysisRowID);
                            n->Log(m, __FUNCTION__);
                            n->Debug("Job submission result [" + qresult + "]", __FUNCTION__);
                            UpdateAnalysisStatus(analysisRowID, "submitted", m, jobid, numseriesdownloaded, "", false, true, 0, 0);
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupSubmitToCluster, LogStatus::success, 0, QString("Submitted job %1 to %2 cluster. Result [%3]").arg(jobid).arg(p.clusterType).arg(qresult), "");
                            RecordPipelineEvent(pipelineid, runnum, -1, "submitAnalysis", m);
                        }
                        else {
                            m = QString("Error submitting job to %1 cluster. analysisRowID %2. Error [%3]  Job submission message [%4]").arg(p.clusterType).arg(analysisRowID).arg(qm).arg(qresult);
                            n->Log(m, __FUNCTION__);
                            UpdateAnalysisStatus(analysisRowID, "error", "Submit error [" + qm + "]", 0, numseriesdownloaded, "", false, true, 0, 0);
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupSubmitToCluster, LogStatus::error, 0, QString("Error submitting job %1 to %2 cluster.  Result [%3]  Error [%4]").arg(jobid).arg(p.clusterType).arg(qresult).arg(qm), "");
                            RecordPipelineEvent(pipelineid, runnum, -1, "errorSubmitAnalysis", m);

                            submiterror = true;
                        }

                        /* number submitted, regardless of success/failure */
                        numsubmitted++;
                        totalSubmitted++;
                        jobsWereSubmitted = true;

                        SetPipelineStatusMessage(pipelineid, QString("Submitted %1%2").arg(s.GetUID()).arg(s.GetStudyNum()));

                        /* check if this module should be running now or not */
                        if (!n->ModuleCheckIfActive()) {
                            m = n->Log("Pipeline module disabled while running. Exiting", __FUNCTION__);
                            RecordPipelineEvent(pipelineid, runnum, -1, "pipelineModuleDisabled", m);
                            SetPipelineStopped(pipelineid, m);
                            SetPipelineProcessStatus("complete",0,0);
                            return 1;
                        }
                        /* wait 10 seconds before submitting the next job */
                        QThread::sleep(10);
                    }
                    else {
                        n->Log("Not Ok to submit job - No data found", __FUNCTION__);
                        /* update the analysis table with the datalog so people can check later on why something didn't process */
                        UpdateAnalysisStatus(analysisRowID, "", "", -1, -1, datalog, false, false, -1, -1);
                        n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCheckIfOkToRun, LogStatus::error, 0, "Not ok to submit job - no data found", "");
                    }
                    n->Log(QString("Submitted [%1] jobs so far").arg(numsubmitted));

                    /* mark the study in the analysis table */
                    if (!submiterror) {
                        if ((numseriesdownloaded > 0) || ((pipelinedep != -1) && (p.depLevel == "study")) || (a.runSupplement) || (a.rerunResults)) {
                            /* do nothing right here... :) */
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupSummary, LogStatus::success, 0, "", "");
                        }
                        else {
                            /* save some database space, since most entries will be blank */
                            UpdateAnalysisStatus(analysisRowID, "NoMatchingSeries", "", -1, -1, "", false, false, -1, -1);
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupSummary, LogStatus::warning, 0, "No matching data", "");
                        }
                    }
                }
                else {
                    n->Log(QString("This analysis [%1] already has an entry in the analysis table").arg(analysisRowID), __FUNCTION__);
                    n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupSummary, LogStatus::warning, 0, "Analysis already has database entry", "");
                }

                if ((numchecked%1000) == 0)
                    n->Log(QString("[%1] studies checked").arg(numchecked), __FUNCTION__);

                /* check if this pipeline is still enabled */
                if (!IsPipelineEnabled(pipelineid)) {
                    RecordPipelineEvent(pipelineid, runnum, -1, "pipelineDisabled", "Pipeline disabled");
                    SetPipelineStopped(pipelineid, "Pipeline disabled while running. Normal stop.");
                    break;
                }
            }
        }
        /* ======================= LEVEL 2 ======================= */
        /* level 2 was once implemented but never used, and fell out of maintenance in the Perl
         * version, so it's been deprecated and removed in the C++ version of NiDB */
        else if (p.level == 2) {
            n->Log("Level 2 (group) pipelines are not implemented in NiDB", __FUNCTION__);
        }
        else {
            n->Log(QString("Invalid pipeline level [%1]").arg(p.level), __FUNCTION__);
        }

        n->Log(QString("Done with %1").arg(p.name));
        RecordPipelineEvent(pipelineid, runnum, -1, "pipelineFinished", "Pipeline finished submitting jobs");
        SetPipelineStopped(pipelineid, "Finished submitting jobs");

        /* check if there have been any completed analyses in the last 60 days */
        q2.prepare("select count(*) 'count' from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.pipeline_id = :pid and analysis_status in ('complete','error','pending','processing','submitted','notcompleted','') and abs(timestampdiff(day, now(), analysis_startdate)) < 60");
        q2.bindValue(":pid", pipelineid);
        n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
        if (q2.size() > 0) {
            q2.first();
            int count = q2.value("count").toInt();
            /* disable the pipeline if there are no analyses completed in the last 60 days */
            if (count < 1) {
                n->Log(QString("Disabling pipeline [%1]. No analyses completed within the past 60 days").arg(p.name));
                DisablePipeline(pipelineid);
            }
        }

    }

    SetPipelineProcessStatus("complete",0,0);

    if (jobsWereSubmitted) {
        n->Log(QString("Done with pipeline module. [%1] total jobs were submitted. Run time %2ms").arg(totalSubmitted).arg(runTimer.elapsed()));
        return true;
    }
    else {
        n->Log(QString("Done with pipeline module. No jobs were submitted. Run time %1ms").arg(runTimer.elapsed()));
        return false;
    }
}


/* ---------------------------------------------------------- */
/* --------- ValidateSCPTarget ------------------------------ */
/* ---------------------------------------------------------- */
/**
 * @brief Check the user, host and remote path of an scp destination (user@host:path) before GetData()
 * copies to it. Newer scp (SFTP mode) takes the remote path literally while legacy scp passes it through the
 * remote shell, so no single quoting works for both; the values are limited to safe characters instead
 * (host/user rules match ValidateClusterSSHArgs() in nidb.cpp)
 * @param user Cluster username
 * @param host Cluster submit hostname
 * @param path Remote destination path (must be absolute)
 * @return Empty string if valid, otherwise an error message
 */
static QString ValidateSCPTarget(QString user, QString host, QString path) {
    static const QRegularExpression hostRE("^[A-Za-z0-9][A-Za-z0-9.\\-]*$");
    static const QRegularExpression userRE("^[A-Za-z0-9_][A-Za-z0-9_.\\-]*$");
    static const QRegularExpression pathRE("^/[A-Za-z0-9._/\\-]*$");

    if ((host == "") || (host.length() > 255) || !hostRE.match(host).hasMatch())
        return "Invalid cluster submit host [" + host + "] for scp data copy";
    if ((user == "") || (user.length() > 64) || !userRE.match(user).hasMatch())
        return "Invalid cluster username [" + user + "] for scp data copy";
    if (!pathRE.match(path).hasMatch())
        return "Analysis path [" + path + "] contains characters that are not allowed for scp data copy (allowed: A-Z a-z 0-9 . _ - /)";
    return "";
}


/* ---------------------------------------------------------- */
/* --------- GetData ---------------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check for required data, and download data to the specified location
 * @param studyid studyRowID
 * @param analysispath anlaysisPath
 * @param uid Subject UID
 * @param analysisRowID analysisRowID
 * @param pipelineid pipelineRowID
 * @param pipelinedep
 * @param deplevel Dependency level
 * @param datadef List of data definition steps
 * @param numdownloaded Number of series downloaded
 * @param datalog Debugging log
 * @param localCopy Always copy with cp, ignoring the pipeline's scp setting. For staging into a local directory (modulePipelineContainer)
 * @return true if data was downloaded, false otherwise
 */
bool modulePipeline::GetData(int studyid, QString analysispath, QString uid, qint64 analysisRowID, int pipelineid, int pipelinedep, QString deplevel, QList<dataDefinitionStep> datadef, int &numdownloaded, QString &datalog, bool localCopy) {

    numdownloaded = 0;
    QStringList dlog;
    datalog = "";
    bool exportBIDS(false);
    QString BIDSExportDir;
    QList<qint64> BIDSseriesids;
    QStringList BIDSmodalities;

    /* get pipeline information, for data copying preferences */
    pipeline p(n);
    p.searchPipelineRowID = pipelineid;
    p.Load();
    if (p.isValid()) {
        n->Debug(p.PrintPipelineVariables());
    }
    else {
        n->Log("Pipeline was not valid: [" + p.msg + "]", __FUNCTION__);
        return false;
    }

    QString submithost;
    QString clusteruser;
    if (p.clusterSubmitHost == "")
        submithost = n->cfg["clustersubmithost"];
    else
        submithost = p.clusterSubmitHost;

    if (p.clusterUser == "")
        clusteruser = n->cfg["clusteruser"];
    else
        clusteruser = p.clusterUser;

    exportBIDS = p.outputBIDS;
    BIDSExportDir = p.BIDSoutputDir;

    /* get information about the study */
    study s(studyid, n);
    if (!s.isValid()) {
        n->Log("Study was not valid: [" + s.msg + "]", __FUNCTION__);
        return false;
    }
    QString firstModality = s.modality;
    int studynum = s.GetStudyNum();
    QString studytype = s.type;

    dlog << QString("Working on study [%1%2]\nstudyid [%3]\nModality [%4]\n").arg(uid).arg(studynum).arg(studyid).arg(firstModality);
    dlog << QString("********** Checking if all required data exists **********");

    /* ------------------------------------------------------------------------
       check all of the steps to see if this data spec is valid
       ------------------------------------------------------------------------ */
    bool stepIsInvalid = false;
    for (int i = 0; i < datadef.size(); i++) {
        QString protocol = datadef[i].searchProtocol;
        QString modality = datadef[i].searchModality.toLower();
        QString imagetype = datadef[i].searchImageType;
        bool enabled = datadef[i].flags.isEnabled;
        //QString type = datadef[i].type;
        QString level = datadef[i].searchDataLevel;
        QString assoctype = datadef[i].searchAssociationType;
        bool optional = datadef[i].flags.isOptional;
        QString numboldreps = datadef[i].searchNumberBOLDReps;
        int stepNum = datadef[i].stepNumber;

        /* its not efficient to do an insert and then a series of updates. But it doesn't need to be very efficient, and it's much easier to program */
        //datadef[i].datadownloadid = RecordDataDownload(-1, analysisRowID, modality, 0, 0, -1, "", i, "");
        //qint64 datadownloadid = datadef[i].datadownloadid;

        /* SQL query object for use throughout this loop */
        QSqlQuery q;

        /* use the correct SQL schema column name for the series_desc... */
        QString seriesdescfield = "series_desc";
        if (modality != "mr")
            seriesdescfield = "series_protocol";

        /* check if the step is enabled */
        if (!enabled) {
            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepCheck, LogStatus::neutral, stepNum, QString("Step %1 is not enabled. Skipped").arg(stepNum), "");
            continue;
        }

        /* check if the step is optional */
        if (optional) {
            dlog << QString("   Step [%1] optional. Skipping").arg(stepNum);
            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepCheck, LogStatus::neutral, stepNum, QString("Step %1 optional. Skipped").arg(stepNum), "");
            continue;
        }

        dlog << QString("   Step [%1] Checking if the following data exist:   protocol [%2]  modality [%3]  imagetype [%4]  enabled [%5]  level [%6]  assoctype [%7]  optional [%8]  numboldreps [%9]").arg(i).arg(protocol).arg(modality).arg(imagetype).arg(enabled).arg(level).arg(assoctype).arg(optional).arg(numboldreps);

        /* make sure the requested modality table exists */
        if (!n->isValidNiDBModality(modality)) {
            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepCheck, LogStatus::error, stepNum, "Modality [" + modality + "] is not valid", "");
            stepIsInvalid = true;
            break;
        }

        QVariantMap binds;

        /* separate any protocols that are actually lists of protocols */
        QStringList prots;
        if (protocol.contains("\""))
            prots = ShellWords(protocol);
        else
            prots << protocol;
        QString protocols = n->BuildInClause("prot", prots, binds);
        if (prots.size() < 1) {
            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepCheck, LogStatus::error, stepNum, "No protocols specified", "");
            stepIsInvalid = true;
            break;
        }

        /* separate image types */
        QStringList types = imagetype.split(QRegularExpression(",\\s*"), Qt::SkipEmptyParts);
        QString imagetypes = n->BuildInClause("imgtype", types, binds);

        /* expand the comparison into SQL */
        QString comparison;
        int num(0);
        bool validComparisonStr = false;
        if (n->GetSQLComparison(numboldreps, comparison, num))
            validComparisonStr = true;

        /* if its a subject level, check the subject for the protocol(s) */
        int subjectid = s.GetSubjectRowID();
        QString studydate = s.datetime.toString("yyyy-MM-dd hh:mm:ss");
        if (level == "subject") {
            //dlog << "   Note: this data step is subject level [" + protocol + "], association type [" + assoctype + "]";

            QString sqlstring;
            if ((assoctype == "nearesttime") || (assoctype == "nearestintime")) {
                /* find the data from the same subject and modality that has the nearest (in time) matching scan */
                dlog << QString("   Searching for data from the same SUBJECT and modality that has the nearest (in time) matching scan");

                sqlstring = QString("SELECT *, `%1_series`.%1series_id FROM `enrollment` JOIN `projects` on `enrollment`.project_id = `projects`.project_id JOIN `subjects` on `subjects`.subject_id = `enrollment`.subject_id JOIN `studies` on `studies`.enrollment_id = `enrollment`.enrollment_id JOIN `%1_series` on `%1_series`.study_id = `studies`.study_id WHERE `subjects`.isactive = 1 AND `studies`.study_modality = '%1' AND `subjects`.subject_id = :subjectid AND trim(`%1_series`.%2) in (%3)").arg(modality).arg(seriesdescfield).arg(protocols);

                if (types.size() > 0)
                    sqlstring += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

                sqlstring += QString(" ORDER BY ABS( DATEDIFF( `%1_series`.series_datetime, :studydatetime ) ) LIMIT 1").arg(modality);

                q.prepare(sqlstring);
                q.bindValue(":subjectid", subjectid);
                q.bindValue(":studydatetime", studydate);
                n->BindValues(q, binds);
            }
            else if ((assoctype == "all") || (assoctype == "entiresubject")) {
                dlog << QString("   Searching for ALL data from the same SUBJECT and modality");

                sqlstring = QString("SELECT *, `%1_series`.%1series_id FROM `enrollment` JOIN `projects` on `enrollment`.project_id = `projects`.project_id JOIN `subjects` on `subjects`.subject_id = `enrollment`.subject_id JOIN `studies` on `studies`.enrollment_id = `enrollment`.enrollment_id JOIN `%1_series` on `%1_series`.study_id = `studies`.study_id WHERE `subjects`.isactive = 1 AND `studies`.study_modality = '%1' AND `subjects`.subject_id = :subjectid AND trim(`%1_series`.%2) in (%3)").arg(modality).arg(seriesdescfield).arg(protocols);

                if (types.size() > 0)
                    sqlstring += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

                q.prepare(sqlstring);
                q.bindValue(":subjectid", subjectid);
                n->BindValues(q, binds);
            }
            else {
                /* find the data from the same subject and modality that has the same study_type */
                dlog << QString("   Searching for data from the same SUBJECT, Modality, and StudyType");

                sqlstring = QString("SELECT *, `%1_series`.%1series_id FROM `enrollment` JOIN `projects` on `enrollment`.project_id = `projects`.project_id JOIN `subjects` on `subjects`.subject_id = `enrollment`.subject_id JOIN `studies` on `studies`.enrollment_id = `enrollment`.enrollment_id JOIN `%1_series` on `%1_series`.study_id = `studies`.study_id WHERE `subjects`.isactive = 1 AND `studies`.study_modality = '%1' AND `subjects`.subject_id = :subjectid AND trim(`%1_series`.%2) in (%3)").arg(modality).arg(seriesdescfield).arg(protocols);

                if (types.size() > 0)
                    sqlstring += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

                sqlstring += " and `studies`.study_type = :studytype";

                q.prepare(sqlstring);
                q.bindValue(":subjectid", subjectid);
                q.bindValue(":studytype", studytype);
                n->BindValues(q, binds);
            }

            n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
            //dlog << n->Debug("SQL used for this search (for debugging) [" +  + "]", __FUNCTION__);
            if (q.size() > 0) {
                //dlog << QString("   Data FOUND for step [%1] (subject level)").arg(i);
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepCheck, LogStatus::success, stepNum, "Data found", "");
            }
            else {
                //dlog << QString("   Data NOT found for step [%1] (subject level)").arg(i);
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepCheck, LogStatus::error, stepNum, "Data not found (subject-level). Stopping search", "");
                stepIsInvalid = true;
                break;
            }
        }
        /* otherwise, check the study for the protocol(s) */
        else {
            QString sqlstring;
            dlog << QString("   Checking the study [%1] for the protocol (%2)").arg(studyid).arg(prots.join(", "));
            /* get a list of series satisfying the search criteria, if it exists */
            sqlstring = QString("select * from %1_series where study_id = :studyid and (trim(%2) in (%3))").arg(modality).arg(seriesdescfield).arg(protocols);
            if (types.size() > 0)
                sqlstring += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

            if (validComparisonStr)
                sqlstring += QString(" and ((numfiles %1 %2) or (dimT %1 %2))").arg(comparison).arg(num);

            q.prepare(sqlstring);
            q.bindValue(":studyid", studyid);
            n->BindValues(q, binds);
            n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
            if (q.size() > 0) {
                //dlog << QString("   Data found for step [%1] - protocol [%2] (study level)").arg(i).arg(protocol);
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepCheck, LogStatus::success, stepNum, "Data found (study level)", "");
            }
            else {
                //dlog << QString("   Data NOT found for step [%1] - protocol [%2] (study level). Stopping search for this step").arg(i).arg(protocol);
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepCheck, LogStatus::error, stepNum, "Data not found (study-level). Stopping search", "");
                stepIsInvalid = true;
                break;
            }
        }
    }
    dlog << "\n ********** Done checking data steps **********";

    /* if it's a subject level dependency, but there is no data found, we don't want to copy any dependencies */
    if ((stepIsInvalid) && (deplevel == "subject")) {
        //dlog << " ********** One of the required steps was invalid because no data was found based on the search criteria. (This was a subject-level dependency) No data will be downloaded. **********";
        dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataCheckSummary, LogStatus::error, 0, "One of the required steps was invalid because no data was found based on the search criteria. (This was a subject-level dependency) No data was downloaded", "");
        datalog = dlog.join("\n");
        return false;
    }

    /* if there is a dependency, don't worry about the previous checks */
    if (pipelinedep != -1)
        stepIsInvalid = false;

    /* any bad data items, then the data spec didn't work out for this subject */
    if (stepIsInvalid) {
        //dlog << " ********** One of the required steps was invalid because no data was found for the search criteria. No data will be downloaded.";
        dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataCheckSummary, LogStatus::error, 0, "One of the required steps was invalid because no data was found based on the search criteria. No data was downloaded", "");
        datalog = dlog.join("\n");
        return false;
    }

    /* ------ end checking the data steps --------------------------------------
        if we get to here, the data spec is valid for this study
        so we can assume all of the data exists, and start copying it
       ------------------------------------------------------------------------- */

    n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataCheckSummary, LogStatus::success, 0, "", "");

    /* if global BIDS export, do that as one step */
    /* get list of seriesids/modalities, pass to archiveio::WriteBIDS() */

    //dlog << "\n ********** Required data for this study exists. Beginning data copy **********\n";
    /* go through list of data search criteria again to do the actual copying */
    for (int i = 0; i < datadef.size(); i++) {
        //QString type = datadef[i].type;
        QString assoctype = datadef[i].searchAssociationType;
        QString behdir = datadef[i].exportBehavioralDirectoryName;
        QString behformat = datadef[i].exportBehavioralDirectoryFormat;
        QString criteria = datadef[i].searchSeriesCriteria;
        QString dataformat = datadef[i].exportDataFormat;
        QString imagetype = datadef[i].searchImageType;
        QString level = datadef[i].searchDataLevel;
        QString location = datadef[i].exportSubDirectoryName;
        QString modality = datadef[i].searchModality.toLower();
        QString numboldreps = datadef[i].searchNumberBOLDReps;
        QString protocol = datadef[i].searchProtocol;
        bool behonly = datadef[i].flags.behOnly;
        bool enabled = datadef[i].flags.isEnabled;
        bool gzip = datadef[i].flags.exportGzip;
        bool optional = datadef[i].flags.isOptional;
        bool preserveseries = datadef[i].flags.exportPreserveSeriesNumber;
        bool usephasedir = datadef[i].flags.exportWritePhaseDirectory;
        bool useseries = datadef[i].flags.exportWriteSeriesDirectory;
        int stepNum = datadef[i].stepNumber;
        //qint64 datadownloadid = datadef[i].datadownloadid;

        QSqlQuery q;

        QVariantMap binds;

        /* separate any protocols that are actually lists of protocols */
        QStringList prots;
        if (protocol.contains("\""))
            prots = ShellWords(protocol);
        else
            prots << protocol;
        QString protocols = n->BuildInClause("prot", prots, binds);

        /* separate image types */
        QStringList types = imagetype.split(QRegularExpression(",\\s*"), Qt::SkipEmptyParts);
        QString imagetypes = n->BuildInClause("imgtype", types, binds);

        /* SQL comparison string */
        QString comparison;
        int num = 0;
        bool validComparisonStr = false;
        if (n->GetSQLComparison(numboldreps, comparison, num))
            validComparisonStr = true;

        dlog << QString("Downloading data for Step %1  -   NumBoldReps [%2]  Comparison [%3]  num [%4]  valid [%5]").arg(i).arg(numboldreps).arg(comparison).arg(num).arg(validComparisonStr);

        /* check to see if we should even run this step */
        if (!enabled) {
            //dlog << n->Debug(QString("This data step [" + protocol + "] is not enabled. Data step will not be downloaded."),__FUNCTION__);
            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::neutral, stepNum, QString("Step %1 disabled").arg(stepNum), "");
            continue;
        }

        if (prots.size() < 1) {
            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::error, stepNum, "No protocols specified", "");
            continue;
        }

        int neareststudynum = -1;

        /* use the correct SQL schema column name for the series_desc... */
        QString seriesdescfield = "series_desc";
        if (modality != "mr")
            seriesdescfield = "series_protocol";

        /* make sure the requested modality table exists */
        if (!n->isValidNiDBModality(modality)) {
            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::error, stepNum, "Modality [" + modality + "] is not valid", "");
            continue;
        }

        QString sqlstring;
        /* get a list of series satisfying the search criteria, if it exists */
        if (level == "study") {
            dlog << "\tGetting list of series that match this (STUDY-level) data step -  protocols [" + prots.join(", ") + "]  criteria [" + criteria + "]  imagetype [" + imagetype + "]";

            sqlstring = QString("select * from %1_series where study_id = :studyid and (trim(%2) in (%3))").arg(modality).arg(seriesdescfield).arg(protocols);
            if (types.size() > 0)
                sqlstring += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

            if (criteria == "first")
                sqlstring += " order by series_num asc limit 1";
            else if (criteria == "last")
                sqlstring += " order by series_num desc limit 1";
            else if (criteria == "largestsize")
                sqlstring += " order by series_size desc, numfiles desc, img_slices desc limit 1";
            else if (criteria == "smallestsize")
                sqlstring += " order by series_size asc, numfiles asc, img_slices asc limit 1";
            else if (criteria == "usesizecriteria") {
                if ((comparison == "") || (num < 0)) {
                    dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::error, stepNum, "Size criteria is blank or invalid", "");
                    continue;
                }
                else
                    sqlstring += QString(" and ((numfiles %1 %2) or (dimT %1 %2)) order by series_num asc").arg(comparison).arg(num);
            }
            else
                sqlstring += " order by series_num asc";

            q.prepare(sqlstring);
            q.bindValue(":studyid", studyid);
            n->BindValues(q, binds);
        }
        else {
            dlog << "\tGetting list of series matching this (SUBJECT-level) data step -  protocols [" + prots.join(", ") + "]  criteria [" + criteria + "]  imagetype [" + imagetype + "]";

            if ((assoctype == "nearesttime") || (assoctype == "nearestintime")) {
                /* find the data from the same subject and modality that has the nearest (in time) matching scan */
                dlog << n->Log("Searching for subject-level data nearest-in-time.", __FUNCTION__);

                /* get the otherstudyid */
                QSqlQuery q2;
                QString sqlstringA;
                sqlstringA = QString("SELECT `studies`.study_id, `studies`.study_num FROM `enrollment` JOIN `projects` on `enrollment`.project_id = `projects`.project_id JOIN `subjects` on `subjects`.subject_id = `enrollment`.subject_id JOIN `studies` on `studies`.enrollment_id = `enrollment`.enrollment_id JOIN `%1_series` on `%1_series`.study_id = `studies`.study_id WHERE `subjects`.isactive = 1 AND `studies`.study_modality = '%1' AND `subjects`.subject_id = :subjectid AND trim(`%1_series`.%2) in (%3)").arg(modality).arg(seriesdescfield).arg(protocols);

                if (types.size() > 0)
                    sqlstringA += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

                sqlstringA += QString(" ORDER BY ABS( DATEDIFF( `%1_series`.series_datetime, :studydatetime ) ) LIMIT 1").arg(modality);
                q2.prepare(sqlstringA);
                q2.bindValue(":subjectid", s.GetSubjectRowID());
                q2.bindValue(":studydatetime", s.datetime.toString("yyyy-MM-dd hh:mm:ss"));
                n->BindValues(q2, binds);

                n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
                int otherstudyid(0);
                if (q2.size() > 0) {
                    q2.first();
                    otherstudyid = q2.value("study_id").toInt();
                    neareststudynum = q2.value("study_num").toInt();
                }
                else {
                    // this data item is probably optional, so go to the next item
                    continue;
                }

                dlog << n->Log(QString("Preparing (subject-level) data search:  protocols [%1]  criteria [%2]  imagetype [%3]").arg(prots.join(", ")).arg(criteria).arg(types.join(", ")), __FUNCTION__);

                /* base SQL string */
                sqlstring = QString("select * from %1_series where study_id = :otherstudyid and trim(%2) in (%3)").arg(modality).arg(seriesdescfield).arg(protocols);
                if (types.size() > 0)
                    sqlstring += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

                /* determine the ORDERing and LIMITs */
                if (criteria == "first")
                    sqlstring += " order by series_num asc limit 1";
                else if (criteria == "last")
                    sqlstring += " order by series_num desc limit 1";
                else if (criteria == "largestsize")
                    sqlstring += " order by series_size desc, numfiles desc, img_slices desc limit 1";
                else if (criteria == "smallestsize")
                    sqlstring += " order by series_size asc, numfiles asc, img_slices asc limit 1";
                else if (criteria == "usesizecriteria")
                    if ((comparison == "") || (num < 0)) {
                        dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::error, stepNum, "Size criteria is blank or invalid", "");
                        continue;
                    }
                    else
                        sqlstring += QString(" and numfiles %1 %2 order by series_num asc").arg(comparison).arg(num);
                else
                    sqlstring += " order by series_num asc";

                q.prepare(sqlstring);
                q.bindValue(":subjectid", s.GetSubjectRowID());
                q.bindValue(":otherstudyid", otherstudyid);
                n->BindValues(q, binds);
            }
            else if ((assoctype == "all") || (assoctype == "entiresubject")) {
                dlog << n->Log("Searching for all subject-level data", __FUNCTION__);
                sqlstring = QString("SELECT *, `%1_series`.%1series_id FROM `enrollment` JOIN `projects` on `enrollment`.project_id = `projects`.project_id JOIN `subjects` on `subjects`.subject_id = `enrollment`.subject_id JOIN `studies` on `studies`.enrollment_id = `enrollment`.enrollment_id JOIN `%1_series` on `%1_series`.study_id = `studies`.study_id WHERE `subjects`.isactive = 1 AND `studies`.study_modality = '%1' AND `subjects`.subject_id = :subjectid AND trim(`%1_series`.%2) in (%3)").arg(modality).arg(seriesdescfield).arg(protocols);

                if (types.size() > 0)
                    sqlstring += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

                if (validComparisonStr)
                    sqlstring += QString(" and ((numfiles %1 %2) or (dimT %1 %2))").arg(comparison).arg(num);

                q.prepare(sqlstring);
                q.bindValue(":subjectid", s.GetSubjectRowID());
                n->BindValues(q, binds);
            }
            else {
                /* find the data from the same subject and modality that has the same study_type */
                dlog << n->Log(QString("Searching for subject-level data with same study type. assoctype [%1]").arg(assoctype), __FUNCTION__);

                sqlstring = QString("SELECT *, `%1_series`.%1series_id FROM `enrollment` JOIN `projects` on `enrollment`.project_id = `projects`.project_id JOIN `subjects` on `subjects`.subject_id = `enrollment`.subject_id JOIN `studies` on `studies`.enrollment_id = `enrollment`.enrollment_id JOIN `%1_series` on `%1_series`.study_id = `studies`.study_id WHERE `subjects`.isactive = 1 AND `studies`.study_modality = '%1' AND `subjects`.subject_id = :subjectid AND trim(`%1_series`.%2) in (%3)").arg(modality).arg(seriesdescfield).arg(protocols);

                if (types.size() > 0)
                    sqlstring += QString(" and `%1_series`.image_type in (%2)").arg(modality).arg(imagetypes);

                if (validComparisonStr)
                    sqlstring += QString(" and ((numfiles %1 %2) or (dimT %1 %2))").arg(comparison).arg(num);

                sqlstring += " and `studies`.study_type = :studytype";

                q.prepare(sqlstring);
                q.bindValue(":subjectid", s.GetSubjectRowID());
                q.bindValue(":studytype", studytype);
                n->BindValues(q, binds);
            }
        }

        if (exportBIDS) {
            /* consolidate the found series */
            QString sql = n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
            while (q.next()) {
                int seriesid = q.value(modality+"series_id").toInt();
                BIDSseriesids.append(seriesid);
                BIDSmodalities.append(modality);
            }
            if (q.size() > 0) {
                //dlog << n->Log(QString("Exporting in BIDS format. Added [%1] series to export. Total series is [%2]").arg(q.size()).arg(BIDSseriesids.size()), __FUNCTION__);
                dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::neutral, stepNum, QString("Added %1 series to BIDS to-do list").arg(q.size()), "");
            }
            else {
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::warning, stepNum, QString("Added no series to BIDS to-do list"), "");
            }
        }
        else {
            int newseriesnum = 1;
            QString sql = n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
            if (q.size() > 0) {

                dlog << n->Debug(QString("Found [%1] matching subject-level series").arg(q.size()), __FUNCTION__);
                /* in theory, data for this analysis exists for this study, so lets now create the analysis directory */
                QString m;
                if (!MakePath(analysispath + "/pipeline", m)) {
                    //dlog << n->Log("Error: unable to create directory [" + analysispath + "/pipeline] - C", __FUNCTION__);
                    UpdateAnalysisStatus(analysisRowID, "error", "Unable to create directory [" + analysispath + "/pipeline]", -1, -1, "", false, true, 0, 0);
                    dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateDirectory, LogStatus::error, 0, "Error creating directory [" + analysispath + "/pipeline]","");
                    continue;
                }
                n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateDirectory, LogStatus::success, 0, analysispath,"");

                while (q.next()) {
                    int localstudynum;
                    n->Debug(QString("NumDownloaded [%1]").arg(numdownloaded), __FUNCTION__);
                    int seriesid = q.value(modality+"series_id").toInt();
                    Q_UNUSED(seriesid)
                    int seriesnum = q.value("series_num").toInt();
                    QString seriesdesc = q.value("series_desc").toString();
                    QString seriesprotocol = q.value("series_protocol").toString();
                    QString seriesdatetime = q.value("series_datetime").toString();
                    QString datatype;
                    if (q.value("data_type").isValid())
                        datatype = q.value("data_type").toString().trimmed();
                    QString phaseplane = q.value("phaseencodedir").toString();
                    int phasepositive;
                    if (q.value("PhaseEncodingDirectionPositive").isNull())
                        phasepositive = -1;
                    else
                        phasepositive = q.value("PhaseEncodingDirectionPositive").toInt();

                    if (seriesdesc == "")
                        seriesdesc = seriesprotocol;

                    if (datatype == "")
                        datatype = modality;

                    if (level == "study") {
                        /* studynum is not returned as part of this current result set, so reuse the studynum from outside this resultset loop */
                        if (neareststudynum == -1)
                            localstudynum = studynum;
                        else
                            localstudynum = neareststudynum;
                    }
                    else {
                        if (neareststudynum == -1)
                            localstudynum = q.value("study_num").toInt();
                        else
                            localstudynum = neareststudynum;
                    }

                    dlog << QString("Beginning to copy data -  protocol [%1]  seriesnum [%2]  seriesdatetime [%3]").arg(seriesdesc).arg(seriesnum).arg(seriesdatetime);

                    QString behoutdir;
                    QString indir = QString("%1/%2/%3/%4/%5").arg(n->cfg["archivedir"]).arg(uid).arg(localstudynum).arg(seriesnum).arg(datatype);
                    QString behindir = QString("%1/%2/%3/%4/beh").arg(n->cfg["archivedir"]).arg(uid).arg(localstudynum).arg(seriesnum);

                    if (!QFile::exists(indir)) {
                        dlog << QString("indir [%1] does NOT exist...").arg(indir);
                        indir = QString("%1/%2/%3/%4").arg(n->cfg["archivedir"]).arg(uid).arg(localstudynum).arg(seriesnum);
                        dlog << QString("... using this indir [%1] instead").arg(indir);
                    }
                    else {
                        dlog << QString("indir [%1] exists").arg(indir);
                    }

                    /* start building the analysis path */
                    QString newanalysispath;
                    if (location == "")
                        newanalysispath = analysispath;
                    else
                        newanalysispath = analysispath + "/" + location;

                    if (behformat == "behnone")
                        dlog << n->Log(QString("Copying imaging data [%1] and behavioral data [%2] into [%3]").arg(indir).arg(behindir).arg(newanalysispath), __FUNCTION__);
                    else
                        dlog << n->Log("Copying imaging data from [" + indir + "] to [" + newanalysispath + "]", __FUNCTION__);

                    /* check if the series numbers are used, and if so, are they preserved */
                    if (useseries) {
                        if (preserveseries) {
                            newanalysispath += QString("/%1").arg(seriesnum);
                            behoutdir = GetBehPath(behformat, analysispath, location, behdir, seriesnum);
                        }
                        else {
                            /* renumber the series */
                            newanalysispath += QString("/%1").arg(newseriesnum);
                            behoutdir = GetBehPath(behformat, analysispath, location, behdir, newseriesnum);
                            newseriesnum++;
                        }
                    }
                    else {
                        behoutdir = GetBehPath(behformat, analysispath, location, behdir, seriesnum);
                    }

                    if (usephasedir) {
                        dlog << QString("\tPhasePlane [" + phaseplane + "] PhasePositive [%1]").arg(phasepositive);

                        QString phasedir = "unknownPE";
                        if ((phaseplane == "COL") && (phasepositive == 1)) phasedir = "AP";
                        if ((phaseplane == "COL") && (phasepositive == 0)) phasedir = "PA";
                        if ((phaseplane == "COL") && (phasepositive == -1)) phasedir = "COL";
                        if ((phaseplane == "ROW") && (phasepositive == 1)) phasedir = "RL";
                        if ((phaseplane == "ROW") && (phasepositive == 0)) phasedir = "LR";
                        if ((phaseplane == "ROW") && (phasepositive == -1)) phasedir = "ROW";

                        newanalysispath += "/" + phasedir;
                    }

                    //QString m;
                    if (MakePath(newanalysispath, m)) {
                        dlog << n->Debug("Created imaging data output directory [" + newanalysispath + "]", __FUNCTION__);
                    }
                    else {
                        dlog << n->Log("Error: unable to create directory [" + newanalysispath + "] message [" + m + "]", __FUNCTION__);
                        UpdateAnalysisStatus(analysisRowID, "error", "Unable to create directory [" + newanalysispath + "]", 0, -1, "", false, true, -1, -1);
                        return false;
                    }

                    SystemCommand("chmod -Rf 777 " + ShellQuote(newanalysispath), true, true);

                    if (!behonly) {
                        /* output the correct file type */
                        if ((dataformat == "dicom") || ((datatype != "dicom") && (datatype != "parrec"))) {
                            QString systemstring;
                            if ((p.dataCopyMethod == "scp") && !localCopy) {
                                QString scperr = ValidateSCPTarget(clusteruser, submithost, newanalysispath);
                                if (scperr != "") {
                                    dlog << n->Log("Error: " + scperr, __FUNCTION__);
                                    UpdateAnalysisStatus(analysisRowID, "error", scperr, 0, -1, "", false, true, -1, -1);
                                    return false;
                                }
                                systemstring = QString("scp %1/* %2").arg(ShellQuote(indir)).arg(ShellQuote(clusteruser + "@" + submithost + ":" + newanalysispath));
                            }
                            else
                                systemstring = QString("time cp -v %1/* %2").arg(ShellQuote(indir)).arg(ShellQuote(newanalysispath));
                            n->Debug(SystemCommand(systemstring, true, true));

                            dlog << n->Log(QString("Finished copying imaging data from [%1] to [%2]").arg(indir).arg(newanalysispath), __FUNCTION__);

                            qint64 c;
                            qint64 b;
                            GetDirSizeAndFileCount(newanalysispath, c, b, true);
                            dlog << n->Log(QString("Imaging data output directory [%1] now contains [%2] files, and is [%3] bytes in size.").arg(newanalysispath).arg(c).arg(b), __FUNCTION__);
                        }
                        else {
                            QString tmpdir = n->cfg["tmpdir"] + "/" + GenerateRandomString(10);
                            m = "";
                            if (MakePath(tmpdir, m)) {
                                dlog << n->Debug("Created temp directory [" + tmpdir + "] for DICOM conversion", __FUNCTION__);
                            }
                            else {
                                dlog << n->Log("Error: unable to create temp directory [" + tmpdir + "] message [" + m + "] for DICOM conversion", __FUNCTION__);
                                UpdateAnalysisStatus(analysisRowID, "error", "Unable to create directory [" + newanalysispath + "]", 0, -1, "", false, true, -1, -1);
                                return false;
                            }

                            int numfilesconv(0);
                            int numfilesrenamed(0);
                            QString binpath = n->cfg["nidbdir"] + "/bin";
                            BIDSMapping mapping;
                            QString localStudyNumStr = QString("%1").arg(localstudynum);
                            QString seriesNumStr = QString("%1").arg(seriesnum);
                            if (!img->ConvertDicom(dataformat, indir, tmpdir, binpath, gzip, false, uid, localStudyNumStr, seriesNumStr, "", "", mapping, datatype, QJsonObject(), numfilesconv, numfilesrenamed, m)) {
                                dlog << n->Log("Error converting DICOM files [" + m + "]", __FUNCTION__);
                                UpdateAnalysisStatus(analysisRowID, "error", "Error converting DICOM files [" + m + "]", 0, -1, "", false, true, -1, -1);
                                return false;
                            }

                            QString systemstring;
                            if ((p.dataCopyMethod == "scp") && !localCopy) {
                                QString scperr = ValidateSCPTarget(clusteruser, submithost, newanalysispath);
                                if (scperr != "") {
                                    dlog << n->Log("Error: " + scperr, __FUNCTION__);
                                    UpdateAnalysisStatus(analysisRowID, "error", scperr, 0, -1, "", false, true, -1, -1);
                                    SafeDeletePath(tmpdir, n->cfg["tmpdir"], m);
                                    return false;
                                }
                                systemstring = QString("scp %1/* %2").arg(ShellQuote(tmpdir)).arg(ShellQuote(clusteruser + "@" + submithost + ":" + newanalysispath));
                            }
                            else
                                systemstring = QString("cp -v %1/* %2").arg(ShellQuote(tmpdir)).arg(ShellQuote(newanalysispath));
                            n->Log(SystemCommand(systemstring, true, true));

                            dlog << "Removing temp directory [" + tmpdir + "]";
                            if (!SafeDeletePath(tmpdir, n->cfg["tmpdir"], m))
                                dlog << n->Log("Error: unable to remove temp directory [" + tmpdir + "] error [" + m + "]", __FUNCTION__);

                            dlog << QString("\tDone copying converted imaging data from [%1] via [%2] to [%3]").arg(indir).arg(tmpdir).arg(newanalysispath);

                            qint64 c;
                            qint64 b;
                            GetDirSizeAndFileCount(newanalysispath, c, b, true);
                            dlog << n->Debug(QString("Imaging output directory [%1] now contains [%2] files, and is [%3] bytes in size.").arg(newanalysispath).arg(c).arg(b), __FUNCTION__);
                            n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::success, stepNum, QString("Imaging data downloaded to [%1]. Directory contains %2 files and is %3 bytes in size").arg(newanalysispath).arg(c).arg(b), "");
                        }
                    }

                    //n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::success, i, "Data downloaded to [" + newanalysispath + "]", "");
                    dlog << QString("\tData for step [%1] downloaded to [%2]").arg(i).arg(newanalysispath);
                    numdownloaded++;

                    /* copy the beh data */
                    if (behformat != "behnone") {
                        dlog << "\tCopying behavioral data";
                        if (!MakePath(behoutdir, m)) {
                            //dlog << n->Log("Error: unable to create behavioral output directory [" + behoutdir + "] message [" + m + "] - F", __FUNCTION__);
                            UpdateAnalysisStatus(analysisRowID, "error", "Unable to create directory [" + newanalysispath + "]", 0, -1, "", false, true, -1, -1);
                            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::error, stepNum, "Error creating behavioral data directory [" + behoutdir + "]", "");
                        }
                        else {
                            dlog << n->Debug("Created behavioral output directory [" + behoutdir + "] - F", __FUNCTION__);

                            QString systemstring = "cp -Rv " + ShellQuote(behindir) + "/* " + ShellQuote(behoutdir);
                            n->Debug(SystemCommand(systemstring, true, true));
                            n->Debug(SystemCommand("chmod -Rf 777 " + ShellQuote(behoutdir), true, true));
                            dlog << QString("Done copying behavioral data from [%1] to [%2]").arg(behindir).arg(behoutdir);

                            qint64 c;
                            qint64 b;
                            GetDirSizeAndFileCount(behoutdir, c, b, true);
                            //dlog << n->Debug(QString("Behavioral output directory now contains [%1] files, and is [%2] bytes in size.").arg(c).arg(b), __FUNCTION__);
                            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::success, stepNum, QString("Behavioral data downloaded to [%1]. Directory contains %2 files and is %3 bytes in size").arg(behoutdir).arg(c).arg(b), "");
                        }
                    }

                    /* give full read/write permissions to everyone */
                    SystemCommand("chmod -Rf 777 " + ShellQuote(newanalysispath), true, true);
                    dlog << n->Debug("Done writing data to [" + newanalysispath + "]", __FUNCTION__);
                }
            }
            else {
                //dlog << "\tError: found no matching subject-level [" + protocol + "] series. SQL: [" + sql + "]";
                if (optional)
                    dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::neutral, stepNum, "Data not found (step is optional)", "");
                else
                    dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStepDownload, LogStatus::error, stepNum, "No matching series", "");
            }
        }
        //n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataStep, LogStatus::neutral, i, "", "");
    }
    if (exportBIDS) {
        if (BIDSseriesids.size() > 0) {
            archiveIO *io = new archiveIO(n);
            QStringList bidsflags = { "BIDS_SUBJECTDIR_UID", "BIDS_STUDYDIR_STUDYNUM" };
            QString m2;
            QString BIDSpath;
            if (BIDSExportDir == "")
                BIDSpath = analysispath;
            else
                BIDSpath = analysispath + "/" + BIDSExportDir;
            if (io->WriteBIDS(BIDSseriesids, BIDSmodalities, BIDSpath, "BIDS Readme", bidsflags, m2)) {
                dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateDirectory, LogStatus::success, 0, analysispath,"");
                dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataDownloadSummary, LogStatus::success, 0, m2, "");
            }
            else {
                dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupCreateDirectory, LogStatus::success, 0, analysispath,"");
                dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataDownloadSummary, LogStatus::warning, 0, m2, "");
            }
            numdownloaded = BIDSseriesids.size();
            delete io;
        }
        else {
            //dlog << n->Log("Exporting in BIDS format, but no series found to export", __FUNCTION__);
            dlog << n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataDownloadSummary, LogStatus::error, 0, "No series found for export in BIDS format", "");
            datalog = dlog.join("\n");
            return false;
        }
    }

    n->LogAnalysisEvent(analysisRowID, AnalysisEvent::SetupDataDownloadSummary, LogStatus::success, 0, QString("Downloaded %1 series").arg(numdownloaded), "");

    datalog = dlog.join("\n");
    return true;
}


/* ---------------------------------------------------------- */
/* --------- UpdateAnalysisStatus --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Update the analysis status
 * @param analysisid analysisRowID
 * @param status Status
 * @param statusmsg Status message
 * @param jobid Cluster job ID
 * @param numseries Number of series downloaded for the analysis
 * @param datalog Data log
 * @param currentStartDate Analysis start date/time
 * @param currentEndDate Analysis end date/time
 * @param supplementFlag true if running a supplement
 * @param rerunFlag true if rerunning an analysis
 * @return true if analysis status was successfully updated, false otherwise
 */
bool modulePipeline::UpdateAnalysisStatus(qint64 analysisid, QString status, QString statusmsg, int jobid, int numseries, QString datalog, bool currentStartDate, bool currentEndDate, int supplementFlag, int rerunFlag) {
    QSqlQuery q;
    QString sqlstring;
    QStringList varsToSet;

    status = status.trimmed();
    statusmsg = statusmsg.trimmed();
    datalog = datalog.trimmed();
    //datatable = datatable.trimmed();

    /* concatenate the SQL statement */
    sqlstring = "update analysis set ";
    if (status != "")
        varsToSet << "analysis_status = :status";
    if (statusmsg != "")
        varsToSet << "analysis_statusmessage = :statusmsg";
    if (datalog != "")
        varsToSet << "analysis_datalog = :datalog";
    //if (datatable != "")
    //    varsToSet << "analysis_datatable = :datatable";
    if (currentStartDate)
        varsToSet << "analysis_startdate = now()";
    if (currentEndDate)
        varsToSet << "analysis_enddate = now()";
    if (jobid >= 0)
        varsToSet << "analysis_qsubid = :jobid";
    if (supplementFlag >= 0)
        varsToSet << "analysis_runsupplement = :supplementflag";
    if (rerunFlag >= 0)
        varsToSet << "analysis_rerunresults = :rerunflag";
    if (numseries > 0)
        varsToSet << "analysis_numseries = :numseries";

    /* return false if there were no variables to update */
    if (varsToSet.size() < 1) {
        n->Log("Unable to update analysis status. No variables set to update");
        return false;
    }

    sqlstring += varsToSet.join(", ") + " where analysis_id = :analysisid";

    /* prepare the SQL statement and bind the values */
    q.prepare(sqlstring);
    if (status != "")
        q.bindValue(":status", status);
    if (statusmsg != "")
        q.bindValue(":statusmsg", statusmsg);
    if (datalog != "")
        q.bindValue(":datalog", datalog);
    //if (datatable != "")
    //    q.bindValue(":datatable", datatable);
    if (jobid >= 0)
        q.bindValue(":jobid", jobid);
    if (numseries >= 0)
        q.bindValue(":numseries", numseries);
    if (supplementFlag >= 0)
        q.bindValue(":supplementflag", supplementFlag);
    if (rerunFlag >= 0)
        q.bindValue(":rerunflag", rerunFlag);

    q.bindValue(":analysisid", analysisid);

    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

    return true;
}


/* ---------------------------------------------------------- */
/* --------- GetBehPath ------------------------------------- */
/* ---------------------------------------------------------- */
QString modulePipeline::GetBehPath(QString behformat, QString analysispath, QString location, QString behdir, int newseriesnum) {
    QString behoutdir;
    if (location == "") {
        if (behformat == "behroot")
            behoutdir = analysispath;
        if (behformat == "behrootdir")
            behoutdir = QString("%1/%2").arg(analysispath).arg(behdir);
        if (behformat == "behseries")
            behoutdir = QString("%1/%2").arg(analysispath).arg(newseriesnum);
        if (behformat == "behseriesdir")
            behoutdir = QString("%1/%2/%3").arg(analysispath).arg(newseriesnum).arg(behdir);
    }
    else {
        if (behformat == "behroot")
            behoutdir = QString("%1/%2").arg(analysispath).arg(location);
        if (behformat == "behrootdir")
            behoutdir = QString("%1/%2/%3").arg(analysispath).arg(location).arg(behdir);
        if (behformat == "behseries")
            behoutdir = QString("%1/%2/%3").arg(analysispath).arg(location).arg(newseriesnum);
        if (behformat == "behseriesdir")
            behoutdir = QString("%1/%2/%3/%4").arg(analysispath).arg(location).arg(newseriesnum).arg(behdir);
    }

    n->Log(QString("Behavioral data output directory [%1]").arg(behoutdir));

    return behoutdir;
}


/* ---------------------------------------------------------- */
/* --------- IsQueueFilled ---------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Check if the number of running jobs for the pipeline exceeds to specified limit
 * @param pid piplineRowID
 * @return 0 if false, 1 if true, 2 if unknown/invalid
 */
int modulePipeline::IsQueueFilled(int pid) {

    /* find out how many processes are allowed to run */
    int numprocallowed = 0;
    QSqlQuery q;
    q.prepare("select pipeline_enabled, pipeline_numproc from pipelines where pipeline_id = :pid");
    q.bindValue(":pid",pid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        numprocallowed = q.value("pipeline_numproc").toInt();
    }

    /* if numprocallowed is 0, the pipeline may have disappeared, or someone set the concurrent limit to 0
       in which case this check will never be valid, so exit the look with a return code of 2 */
    if (numprocallowed == 0)
        return 2;

    /* find out how many processes are actually running */
    int numprocrunning = 0;
    q.prepare("select count(*) 'count' from analysis where pipeline_id = :pid and (analysis_status = 'processing' or analysis_status = 'started' or analysis_status = 'submitted' or analysis_status = 'pending')");
    q.bindValue(":pid",pid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        numprocrunning = q.value("count").toInt();
    }

    if (numprocrunning >= numprocallowed)
        return 1;
    else
        return 0;
}


/* ---------------------------------------------------------- */
/* --------- GetGroupList ----------------------------------- */
/* ---------------------------------------------------------- */
QStringList modulePipeline::GetGroupList(int pid) {

    QStringList grouplist;

    /* get list of groups associated with this pipeline */

    QSqlQuery q;
    q.prepare("select pipeline_groupid from pipelines where pipeline_id = :pid");
    q.bindValue(":pid",pid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();

        /* pipeline_groupid is a comma-separated list. Keep only valid integer IDs */
        QStringList groupids;
        foreach (QString id, q.value("pipeline_groupid").toString().split(",", Qt::SkipEmptyParts)) {
            id = id.trimmed();
            if (IsInt(id))
                groupids << id;
        }

        if (groupids.size() > 0) {
            QVariantMap binds;
            QSqlQuery q2;
            q2.prepare("select group_name from groups where group_id in (" + n->BuildInClause("groupid", groupids, binds) + ")");
            n->BindValues(q2, binds);
            n->SQLQuery(q2, __FUNCTION__, __FILE__, __LINE__);
            while (q2.next())
                grouplist.append(q2.value("group_name").toString());
        }
    }

    return grouplist;
}


/* ---------------------------------------------------------- */
/* --------- GetPipelineList -------------------------------- */
/* ---------------------------------------------------------- */
QList<int> modulePipeline::GetPipelineList() {
    QList<int> a;

    /* get list of enabled pipelines */
    QSqlQuery q("select * from pipelines where pipeline_enabled = 1 order by pipeline_createdate asc");
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        while (q.next()) {
            int pid = q.value("pipeline_id").toInt();
            a.append(pid);
        }
        n->Log(QString("Found [%1] enabled pipelines").arg(a.size()));
    }
    else
        n->Log("Found 0 enabled pipelines");

    return a;
}


/* ---------------------------------------------------------- */
/* --------- CheckDependency -------------------------------- */
/* ---------------------------------------------------------- */
QString modulePipeline::CheckDependency(int sid, int pipelinedep) {

    QString status;

    /* check if the dependency exists */
    QSqlQuery q;
    q.prepare("select * from analysis where study_id = :sid and pipeline_id = :pipelinedep");
    q.bindValue(":sid", sid);
    q.bindValue(":pipelinedep", pipelinedep);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() < 1) {
        status = "NoMatchingStudyDependency";
    }
    else {
        /* check if the dependency is complete */
        q.prepare("select * from analysis where study_id = :sid and pipeline_id = :pipelinedep and analysis_status = 'complete'");
        q.bindValue(":sid", sid);
        q.bindValue(":pipelinedep", pipelinedep);
        n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() < 1) {
            status = "IncompleteDependency";
        }
        else {
            /* check if the dependency is marked as bad */
            q.prepare("select * from analysis where study_id = :sid and pipeline_id = :pipelinedep and (analysis_isbad <> 1 or analysis_isbad is null)");
            q.bindValue(":sid", sid);
            q.bindValue(":pipelinedep", pipelinedep);
            n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
            if (q.size() < 1)
                status = "BadDependency";
        }
    }

    return status;
}


/* ---------------------------------------------------------- */
/* --------- IsPipelineEnabled ------------------------------ */
/* ---------------------------------------------------------- */
bool modulePipeline::IsPipelineEnabled(int pid) {

    bool enabled = false;

    QSqlQuery q;
    q.prepare("select * from pipelines where pipeline_id = :pid");
    q.bindValue(":pid", pid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        if (q.value("pipeline_enabled").toBool()) {
            enabled = true;
        }
    }

    return enabled;
}


/* ---------------------------------------------------------- */
/* --------- SetPipelineStopped ----------------------------- */
/* ---------------------------------------------------------- */
void modulePipeline::SetPipelineStopped(int pid, QString msg) {
    QSqlQuery q;
    q.prepare("update pipelines set pipeline_status = 'stopped', pipeline_statusmessage = :msg, pipeline_lastfinish = now() where pipeline_id = :pid");
    q.bindValue(":pid", pid);
    q.bindValue(":msg", msg);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- SetPipelineDisabled ---------------------------- */
/* ---------------------------------------------------------- */
void modulePipeline::SetPipelineDisabled(int pid) {

    QSqlQuery q;
    q.prepare("update pipelines set pipeline_enabled = 0 where pipeline_id = :pid");
    q.bindValue(":pid", pid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- SetPipelineRunning ----------------------------- */
/* ---------------------------------------------------------- */
void modulePipeline::SetPipelineRunning(int pid, QString msg) {

    QSqlQuery q;
    q.prepare("update pipelines set pipeline_status = 'running', pipeline_statusmessage = :msg, pipeline_laststart = now() where pipeline_id = :pid");
    q.bindValue(":pid", pid);
    q.bindValue(":msg", msg);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- SetPipelineStatusMessage ----------------------- */
/* ---------------------------------------------------------- */
void modulePipeline::SetPipelineStatusMessage(int pid, QString msg) {

    QSqlQuery q;
    q.prepare("update pipelines set pipeline_statusmessage = :msg where pipeline_id = :pid");
    q.bindValue(":pid", pid);
    q.bindValue(":msg", msg);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- GetPipelineStatus ------------------------------ */
/* ---------------------------------------------------------- */
QString modulePipeline::GetPipelineStatus(int pipelineid) {
    QString status;
    QSqlQuery q;
    q.prepare("select pipeline_status from pipelines where pipeline_id = :pid");
    q.bindValue(":pid", pipelineid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        status = q.value("pipeline_status").toString();
    }
    return status;
}

/* ---------------------------------------------------------- */
/* --------- SetPipelineProcessStatus ----------------------- */
/* ---------------------------------------------------------- */
void modulePipeline::SetPipelineProcessStatus(QString status, int pipelineid, int studyid) {

    QSqlQuery q;

    if (status == "started") {
        q.prepare("insert ignore into pipeline_procs (pp_processid, pp_status, pp_startdate, pp_lastcheckin, pp_currentpipeline, pp_currentsubject, pp_currentstudy) values (:processid,'started',now(),now(),0,0,0)");
        q.bindValue(":processid", QCoreApplication::applicationPid());
    }
    else if (status == "complete") {
        q.prepare("delete from pipeline_procs where pp_processid = :processid");
        q.bindValue(":processid", QCoreApplication::applicationPid());
    }
    else {
        q.prepare("update pipeline_procs set pp_status = 'running', pp_lastcheckin = now(), pp_currentpipeline = :pipelineid, pp_currentstudy = :studyid where pp_processid = :processid");
        q.bindValue(":pipelineid", pipelineid);
        q.bindValue(":studyid", studyid);
        q.bindValue(":processid", QCoreApplication::applicationPid());
    }

    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- GetUIDStudyNumListByGroup ---------------------- */
/* ---------------------------------------------------------- */
QStringList modulePipeline::GetUIDStudyNumListByGroup(QString group) {

    QStringList uidlist;

    /* get list of groups associated with this pipeline */
    QSqlQuery q;
    q.prepare("select concat(uid,cast(study_num as char)) 'uidstudynum' from group_data a left join studies b on a.data_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id left join subjects d on c.subject_id = d.subject_id where a.group_id = (select group_id from groups where group_name = :group) group by d.uid order by d.uid,b.study_num");
    q.bindValue(":group", group);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        while (q.next()) {
            QString uidstudynum = q.value("uidstudynum").toString().trimmed();
            uidlist.append(uidstudynum);
        }
    }

    return uidlist;
}


/* ---------------------------------------------------------- */
/* --------- GetUIDStudyNumListByStudyIDs ------------------- */
/* ---------------------------------------------------------- */
QStringList modulePipeline::GetUIDStudyNumListByStudyIDs(QList<int> studyRowIDs) {
    QStringList uidlist;

    if (studyRowIDs.size() > 0) {
        /* get list of groups associated with this pipeline */
        QSqlQuery q;
        q.prepare("select concat(c.uid,cast(a.study_num as char)) 'uidstudynum' from studies a left join enrollment b on a.enrollment_id = b.enrollment_id left join subjects c on b.subject_id = c.subject_id where a.study_id in (" + JoinIntArray(studyRowIDs, ",") + ") order by uidstudynum");
        n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            while (q.next()) {
                QString uidstudynum = q.value("uidstudynum").toString().trimmed();
                uidlist.append(uidstudynum);
            }
        }
    }

    return uidlist;
}


/* ---------------------------------------------------------- */
/* --------- GetPipelineSteps ------------------------------- */
/* ---------------------------------------------------------- */
QList<pipelineStep> modulePipeline::GetPipelineSteps(int pipelineid, int version) {

    QList<pipelineStep> steps;

    /* get steps */
    QSqlQuery q;
    q.prepare("select * from pipeline_steps where pipeline_id = :pipelineid and pipeline_version = :version order by ps_order asc");
    q.bindValue(":pipelineid", pipelineid);
    q.bindValue(":version", version);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        while (q.next()) {
            pipelineStep rec;
            rec.id = q.value("pipelinestep_id").toInt();
            rec.command = q.value("ps_command").toString();
            rec.supplement = q.value("ps_supplement").toBool();
            rec.workingDir = q.value("ps_workingdir").toString();
            rec.order = q.value("ps_order").toInt();
            rec.description = q.value("ps_description").toString();
            rec.logged = q.value("ps_logged").toBool();
            rec.enabled = q.value("ps_enabled").toBool();
            if (rec.logged) {
                if (rec.supplement)
                    rec.logfile = QString("SupplementStep%1").arg(rec.order);
                else
                    rec.logfile = QString("Step%1").arg(rec.order);
            }
            steps.append(rec);
        }
    }

    return steps;
}


/* ---------------------------------------------------------- */
/* --------- GetPipelineDataDef ----------------------------- */
/* ---------------------------------------------------------- */
QList<dataDefinitionStep> modulePipeline::GetPipelineDataDef(int pipelineid, int version) {

    QList<dataDefinitionStep> datadef;

    /* get data definition */
    QSqlQuery q;
    q.prepare("select * from pipeline_data_def where pipeline_id = :pipelineid and pipeline_version = :version order by pdd_type, pdd_order asc");
    q.bindValue(":pipelineid", pipelineid);
    q.bindValue(":version", version);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        while (q.next()) {
            dataDefinitionStep rec;
            rec.dataDownloadID = -1;
            rec.exportBehavioralDirectoryFormat = q.value("pdd_behformat").toString().trimmed();
            rec.exportBehavioralDirectoryName = q.value("pdd_behdir").toString().trimmed();
            rec.exportDataFormat = q.value("pdd_dataformat").toString().trimmed();
            rec.exportSubDirectoryName = q.value("pdd_location").toString().trimmed();
            rec.flags.behOnly = q.value("pdd_behonly").toBool();
            rec.flags.exportGzip = q.value("pdd_gzip").toBool();
            rec.flags.exportPreserveSeriesNumber = q.value("pdd_preserveseries").toBool();
            rec.flags.exportWritePhaseDirectory = q.value("pdd_usephasedir").toBool();
            rec.flags.exportWriteSeriesDirectory = q.value("pdd_useseries").toBool();
            rec.flags.isEnabled = q.value("pdd_enabled").toBool();
            rec.flags.isOptional = q.value("pdd_optional").toBool();
            rec.id = q.value("pipelinedatadef_id").toInt();
            rec.searchAssociationType = q.value("pdd_assoctype").toString().trimmed();
            rec.searchDataLevel = q.value("pdd_level").toString().trimmed();
            rec.searchImageType = q.value("pdd_imagetype").toString().trimmed();
            rec.searchModality = q.value("pdd_modality").toString().trimmed();
            rec.searchNumberBOLDReps = q.value("pdd_numboldreps").toString().trimmed();
            rec.searchProtocol = q.value("pdd_protocol").toString().trimmed();
            rec.searchSeriesCriteria = q.value("pdd_seriescriteria").toString().trimmed();
            rec.stepNumber = q.value("pdd_order").toInt();
            //rec.type = q.value("pdd_type").toString().trimmed();
            datadef.append(rec);
        }
    }
    return datadef;
}


/* ---------------------------------------------------------- */
/* --------- FormatCommand ---------------------------------- */
/* ---------------------------------------------------------- */
QString modulePipeline::FormatCommand(int pipelineid, QString clusteranalysispath, QString command, QString analysispath, qint64 analysisid, QString uid, int studynum, QString studydatetime, QString pipelinename, QString workingdir, QString description) {

    Q_UNUSED(clusteranalysispath)

    if (command.trimmed() == "")
        return "";

    command.replace("{NOLOG}",""); /* remove any {NOLOG} commands */
    command.replace("{NOCHECKIN}",""); /* remove any {NOCHECKIN} commands */
    command.replace("{PROFILE}",""); /* remove any {PROFILE} commands */
    command.replace(QRegularExpression(QStringLiteral("[\\x00-\\x1F]")),""); /* remove any non-printable ASCII control characters */
    command.replace("{analysisrootdir}", analysispath, Qt::CaseInsensitive);
    command.replace("{analysisid}", QString("%1").arg(analysisid), Qt::CaseInsensitive);
    command.replace("{subjectuid}", uid, Qt::CaseInsensitive);
    command.replace("{studynum}", QString("%1").arg(studynum), Qt::CaseInsensitive);
    command.replace("{uidstudynum}", QString("%1%2").arg(uid).arg(studynum), Qt::CaseInsensitive);
    command.replace("{studydatetime}", studydatetime, Qt::CaseInsensitive);
    command.replace("{pipelinename}", pipelinename, Qt::CaseInsensitive);
    command.replace("{workingdir}", workingdir, Qt::CaseInsensitive);
    command.replace("{description}", description, Qt::CaseInsensitive);

    /* expand {groups} */
    QStringList groups = GetGroupList(pipelineid);
    QString grouplist = groups.join(" ");
    command.replace("{groups}", grouplist, Qt::CaseInsensitive);

    QStringList alluidstudynums;
    foreach (QString group, groups) {
        QStringList uidStudyNums = GetUIDStudyNumListByGroup(group);
        alluidstudynums.append(uidStudyNums);
        QString uidlist = uidStudyNums.join(" ");
        command.replace("{uidstudynums_"+group+"}", uidlist, Qt::CaseInsensitive);
        command.replace("{numsubjects_"+group+"}", QString("%1").arg(uidStudyNums.size()), Qt::CaseInsensitive);
    }
    QString alluidlist = alluidstudynums.join(" ");
    command.replace("{uidstudynums}", alluidlist, Qt::CaseInsensitive);
    command.replace("{numsubjects}", QString("%1").arg(alluidstudynums.size()), Qt::CaseInsensitive);

    /* {command} is deprecated. It used to be replaced with the command itself, which duplicated the command text
       and left a literal {command} behind, so it is now removed */
    if (command.contains("{command}", Qt::CaseInsensitive)) {
        n->Log("Removed deprecated pipeline variable {command} from command [" + command + "]", __FUNCTION__);
        command.replace("{command}", "", Qt::CaseInsensitive);
    }

    /* if there is a semi-colon at the end of the line, remove it (it will prevent logging) */
    if (command.right(1) == ";")
        command.chop(1);

    return command;
}


/* ---------------------------------------------------------- */
/* --------- CreateClusterJobFile --------------------------- */
/* ---------------------------------------------------------- */
bool modulePipeline::CreateClusterJobFile(QString jobfilename, const pipeline &p, qint64 analysisid, QString uid, int studynum, QString analysispath, QString studydatetime, QList<pipelineStep> steps, bool runsupplement) {

    bool rerunresults(false);

    /* check if this analysis only needs part of it rerun, and not the whole thing */
    QSqlQuery q;
    q.prepare("select * from analysis where analysis_id = :analysisid");
    q.bindValue(":analysisid", analysisid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        q.first();
        rerunresults = q.value("analysis_rerunresults").toBool();
    }

    QString jobfile;
    QString clusteranalysispath = analysispath;
    QString localanalysispath = QString("%1/%2-%3").arg(p.tmpDir).arg(p.name).arg(analysisid);

    n->Log("Cluster analysis path [" + analysispath + "]");
    n->Log("Local analysis path (temp directory) [" + localanalysispath + "]");

    /* check if any of the variables might be blank */
    if (analysispath == "") {
        n->Log("analysispath was blank", __FUNCTION__);
        return false;
    }
    if (localanalysispath == "") {
        n->Log("localanalysispath was blank", __FUNCTION__);
        return false;
    }
    if (analysisid < 0) {
        n->Log(QString("analysisid was [%1]").arg(analysisid), __FUNCTION__);
        return false;
    }
    if (uid == "") {
        n->Log("uid was blank", __FUNCTION__);
        return false;
    }
    if (studynum < 0) {
        n->Log(QString("studynum was [%1]").arg(studynum), __FUNCTION__);
        return false;
    }
    if (studydatetime == "") {
        n->Log("studydatetime was blank", __FUNCTION__);
        return false;
    }

    /* different submission parameters for slurm */
    if (p.clusterType == "slurm") {
        jobfile += "#!/bin/bash -l\n";
        if (runsupplement)
            jobfile += "#SBATCH -J " + RemoveNonAlphaNumericChars(p.name) + "-supplement\n";
        else
            jobfile += "#SBATCH -J " + RemoveNonAlphaNumericChars(p.name) + "\n";

        jobfile += "#SBATCH --nodes=1\n";
        jobfile += "#SBATCH --partition=" + p.clusterQueue + "\n";
        jobfile += "#SBATCH -o " + analysispath + "/pipeline/%x.o%j\n";
        jobfile += "#SBATCH -e " + analysispath + "/pipeline/%x.e%j\n";
        jobfile += QString("#SBATCH --mem-per-cpu=%1G\n").arg(int(ceil(p.clusterMemory)));
        jobfile += QString("#SBATCH --ntasks=1 --cpus-per-task=%1\n").arg(p.clusterNumCores);
        if (p.clusterMaxWallTime > 0) {
            int hours = int(floor(p.clusterMaxWallTime/60));
            int min = p.clusterMaxWallTime % 60;

            if (min < 10)
                jobfile += QString("#SBATCH -t %1:0%2:00\n").arg(hours).arg(min);
            else
                jobfile += QString("#SBATCH -t %1:%2:00\n").arg(hours).arg(min);
        }
    }
    else { /* assume SGE otherwise. The job file uses bash features (local, export -f), so it needs bash even when run by hand */
        jobfile += "#!/bin/bash\n";
        if (runsupplement)
            jobfile += "#$ -N " + RemoveNonAlphaNumericChars(p.name) + "-supplement\n";
        else
            jobfile += "#$ -N " + RemoveNonAlphaNumericChars(p.name) + "\n";

        jobfile += "#$ -S /bin/bash\n";
        jobfile += "#$ -j y\n";
        jobfile += "#$ -o " + analysispath + "/pipeline/\n";
        jobfile += "#$ -V\n";
        jobfile += "#$ -u " + n->cfg["queueuser"] + "\n";
        if (p.clusterMaxWallTime > 0) {
            int hours = int(floor(p.clusterMaxWallTime/60));
            int min = p.clusterMaxWallTime % 60;

            if (min < 10)
                jobfile += QString("#$ -l h_rt=%1:0%2:00\n").arg(hours).arg(min);
            else
                jobfile += QString("#$ -l h_rt=%1:%2:00\n").arg(hours).arg(min);
        }
    }

    jobfile += "echo Hostname: `hostname`\n";
    jobfile += "echo Username: `whoami`\n\n";

    /* create a new per-analysis token for analysisapi.php (the HTTP check-in API used by job scripts).
     * Only the SHA-256 of the token is stored; the raw token is only in the job script */
    QByteArray tokenBytes(32, 0);
    QRandomGenerator::system()->fillRange(reinterpret_cast<quint32*>(tokenBytes.data()), tokenBytes.size()/sizeof(quint32));
    QString apiToken = QString(tokenBytes.toHex());
    q.prepare("update analysis set analysis_apitoken = :tokenhash where analysis_id = :analysisid");
    q.bindValue(":tokenhash", QString(QCryptographicHash::hash(apiToken.toUtf8(), QCryptographicHash::Sha256).toHex()));
    q.bindValue(":analysisid", analysisid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    jobfile += QString("NIDB_ANALYSISID=%1; export NIDB_ANALYSISID;\n").arg(analysisid);
    jobfile += QString("NIDB_APITOKEN=%1; export NIDB_APITOKEN;\n").arg(apiToken);
    jobfile += QString("NIDB_APIURL=%1/analysisapi.php; export NIDB_APIURL;\n\n").arg(n->cfg["siteurl"]);

    /* bash function to call analysisapi.php. Exported so child bash scripts (such as the result script) can call it.
     * Prints the JSON response and returns non-zero if the call failed. See doc/analysis-api.md
     * The timeouts stop a hung web server from hanging the job forever */
    jobfile += "nidbapi() {\n";
    jobfile += "    local response\n";
    jobfile += "    response=$(curl -sS --connect-timeout 30 --max-time 300 --retry 3 \"$NIDB_APIURL\" -d \"analysisid=$NIDB_ANALYSISID\" --data-urlencode \"token=$NIDB_APITOKEN\" --data-urlencode \"hostname=$(hostname)\" \"$@\")\n";
    //jobfile += "    echo \"$response\"\n";
    //jobfile += "    echo \"$response\" | grep -q '\"success\":true'\n";
    jobfile += "}\n";
    jobfile += "export -f nidbapi\n\n";

    /* add CPU/memory profiling to the job - writes a log to <analysispath>/pipeline/usage_<jobid>.tsv
     * Requires cgroup v2; does nothing on cgroup v1 nodes. Names are prefixed with nidb_/NIDB_ so they don't collide with variables in the user's step commands.
     * The monitor is started inside a command substitution so it is not a child of the job shell, otherwise a bare 'wait' in a step command would wait on it forever */
    jobfile += "NIDB_MON_LOG=" + ShellQuote(analysispath + "/pipeline") + "/usage_${SLURM_JOB_ID:-$JOB_ID}.tsv\n";
    jobfile += "nidb_monitor_usage() {\n";
    jobfile += "    local interval=30\n";
    jobfile += "    local cg=\"/sys/fs/cgroup$(grep '^0::' /proc/self/cgroup | cut -d: -f3)\"\n";
    jobfile += "    [ -f \"$cg/cpu.stat\" ] && [ -f \"$cg/memory.current\" ] || return 0\n";
    jobfile += "    local prev_u=$(awk '/^usage_usec/{print $2}' \"$cg/cpu.stat\")\n";
    jobfile += "    local prev_t=$(date +%s%N)\n";
    jobfile += "    echo \"# memory.max: $(cat \"$cg/memory.max\" 2>/dev/null)\" > \"$NIDB_MON_LOG\"\n";
    jobfile += "    echo -e \"epoch\tcores_used\tmem_current_mib\tanon_mib\tfile_mib\tpeak_mib\" >> \"$NIDB_MON_LOG\"\n";
    jobfile += "    while sleep \"$interval\"; do\n";
    jobfile += "        local u=$(awk '/^usage_usec/{print $2}' \"$cg/cpu.stat\")\n";
    jobfile += "        local t=$(date +%s%N)\n";
    jobfile += "        local cur=$(cat \"$cg/memory.current\")\n";
    jobfile += "        local peak=$(cat \"$cg/memory.peak\" 2>/dev/null || echo 0)\n";
    jobfile += "        local anon file\n";
    jobfile += "        read anon file < <(awk '$1==\"anon\"{a=$2} $1==\"file\"{f=$2} END{print a, f}' \"$cg/memory.stat\")\n";
    jobfile += "        awk -v du=$((u - prev_u)) -v dt=$(( (t - prev_t) / 1000 )) -v now=$((t / 1000000000)) -v cur=\"$cur\" -v anon=\"$anon\" -v file=\"$file\" -v peak=\"$peak\" 'BEGIN { m = 1048576\n";
    jobfile += "            printf \"%d\t%.3f\t%.1f\t%.1f\t%.1f\t%.1f\\n\",\n";
    jobfile += "                 now, (dt > 0 ? du/dt : 0), cur/m, anon/m, file/m, peak/m }' >> \"$NIDB_MON_LOG\"\n";
    jobfile += "        prev_u=$u; prev_t=$t\n";
    jobfile += "    done\n";
    jobfile += "}\n";
    jobfile += "NIDB_MON_PID=$(nidb_monitor_usage </dev/null >/dev/null 2>&1 & echo $!)\n";
    jobfile += "trap 'kill $NIDB_MON_PID 2>/dev/null' EXIT\n\n";

    /* do the first checkin from the cluster */
    if ((p.resultScript != "") && (rerunresults)) {
        jobfile += "nidbapi -d action=checkin -d status=startedrerun --data-urlencode \"message=Cluster processing re-run started\"\n";
    }
    else if (runsupplement) {
        jobfile += "nidbapi -d action=checkin -d status=startedsupplement --data-urlencode \"message=Supplement processing started\"\n";
    }
    else {
        jobfile += "nidbapi -d action=checkin -d status=started --data-urlencode \"message=Cluster processing started\"\n";
    }

    if (analysispath != "")
        jobfile += "cd " + ShellQuote(analysispath) + ";\n";

    if (p.useTmpDir) {
        jobfile += "nidbapi -d action=checkin -d status=processing --data-urlencode \"message=Beginning data copy to /tmp\"\n";
        jobfile += "mkdir -pv " + ShellQuote(localanalysispath) + "\n";
        jobfile += "cp -Rv " + ShellQuote(analysispath) + "/* " + ShellQuote(localanalysispath) + "/\n";
        jobfile += "nidbapi -d action=checkin -d status=processing --data-urlencode \"message=Done copying data to /tmp\"\n";
    }

    QDir::setCurrent(clusteranalysispath);
    if (!rerunresults) {

        /* get the number of regular vs supplement steps */
        int regSize(0), supSize(0);
        for (int i=0; i<steps.size(); i++) {
            if (steps[i].supplement)
                supSize++;
            else
                regSize++;
        }

        /* go through list of data search criteria */
        for (int i=0; i<steps.size(); i++) {
            int order = steps[i].order;
            bool issupplement = steps[i].supplement;
            QString command = steps[i].command;
            QString workingdir = steps[i].workingDir;
            QString description = steps[i].description;
            bool logged = steps[i].logged;
            bool enabled = steps[i].enabled;
            QString logfile = steps[i].logfile;
            bool checkedin = true;
            bool profile = false;

            /* only run supplement commands if we are running a supplement, and vice-versa */
            if ((runsupplement && !issupplement) || (!runsupplement && issupplement)) {
                n->Debug(QString("runsupplement [%1]  issupplement [%2]").arg(runsupplement).arg(issupplement));
                continue;
            }

            QString supplement;
            int size(0);
            if (issupplement) {
                supplement = "supplement-";
                size = supSize;
            }
            else
                size = regSize;

            /* check for flags */
            if ((command.contains("{NOLOG}")) || (description.contains("{NOLOG}")))
                logged = false;
            if ((command.contains("{NOCHECKIN}")) || (description.contains("{NOCHECKIN}")))
                checkedin = false;
            if ((command.contains("{PROFILE}")) || (description.contains("{PROFILE}")))
                profile = true;

            /* format the command (replace pipeline variables, etc) */
            if (p.useTmpDir)
                command = FormatCommand(p.GetPipelineRowID(), clusteranalysispath, command, localanalysispath, analysisid, uid, studynum, studydatetime, p.name, workingdir, description);
            else
                command = FormatCommand(p.GetPipelineRowID(), clusteranalysispath, command, analysispath, analysisid, uid, studynum, studydatetime, p.name, workingdir, description);

            /* add the step checkin. The description is written as a comment, so flatten any newlines,
               otherwise the following lines would be run as commands. The command is quoted for the echo,
               otherwise the echo line itself would run anything after a ; | && > or inside $() in the command */
            if (checkedin) {
                QString cleandesc = description;
                cleandesc.replace("\r", " ").replace("\n", " ");
                jobfile += QString("nidbapi -d action=checkin -d status=processing -d step=%1 --data-urlencode \"message=Processing %2step %1 of %3\"\n").arg(order).arg(supplement).arg(size);
                jobfile += "\n# " + cleandesc + "\necho Running " + ShellQuote(command) + "\n";
            }

            /* prepend with 'time' if the neither NOLOG nor NOCHECKIN are specified */
            if (profile && logged && checkedin)
                command = "/usr/bin/time -v " + command;

            /* write to a log file if logging is requested */
            if (logged)
                command += " >> " + ShellQuote(analysispath + "/pipeline/" + logfile);

            if (workingdir != "")
                jobfile += "cd " + workingdir + ";\n";

            /* disable the step if necessary */
            if (!enabled)
                jobfile += "# ";

            jobfile += command + "\n";
        }
    }
    if (p.useTmpDir) {
        jobfile += "nidbapi -d action=checkin -d status=processing --data-urlencode \"message=Copying data from temp dir\"\n";
        jobfile += "cp -Ruv " + ShellQuote(localanalysispath) + "/* " + ShellQuote(analysispath) + "/\n";
        jobfile += "nidbapi -d action=checkin -d status=processing --data-urlencode \"message=Deleting temp dir\"\n";
        jobfile += "rm --preserve-root -rv " + ShellQuote(localanalysispath) + "\n";
    }

    if ((p.resultScript.trimmed() != "") && (rerunresults)) {
        /* add on the result script command */
        QString resultcommand = FormatCommand(p.GetPipelineRowID(), clusteranalysispath, p.resultScript, analysispath, analysisid, uid, studynum, studydatetime, p.name, "", "");
        jobfile += "nidbapi -d action=checkin -d status=processing --data-urlencode \"message=Processing result script\"\n";
        jobfile += resultcommand + " > " + ShellQuote(analysispath + "/pipeline/stepResults.log") + " 2>&1\n";

        jobfile += "nidbapi -d action=checkin -d status=completererun --data-urlencode \"message=Results re-run complete\"\n";
        jobfile += "chmod -Rf 777 " + ShellQuote(analysispath) + "\n";
    }
    else {
        /* run the results import script */
        if (p.resultScript.trimmed() != "") {
            QString resultcommand = FormatCommand(p.GetPipelineRowID(), clusteranalysispath, p.resultScript, analysispath, analysisid, uid, studynum, studydatetime, p.name, "", "");
            jobfile += "nidbapi -d action=checkin -d status=processing --data-urlencode \"message=Processing result script\"\n";
            jobfile += resultcommand + " > " + ShellQuote(analysispath + "/pipeline/stepResults.log") + " 2>&1\n";
        }

        /* clean up and log everything */
        /* disksize is summed with awk, because 'du -c' prints a separate total for each batch of files that find passes it */
        jobfile += "nidbapi -d action=checkin -d status=processing --data-urlencode \"message=Updating analysis files\"\n";
        jobfile += "nidbapi -d action=updateanalysis -d \"numfiles=$(find " + ShellQuote(analysispath) + " -type f | wc -l)\" -d \"disksize=$(find " + ShellQuote(analysispath) + " -type f -links 1 -printf '%s\\n' | awk '{s+=$1} END {printf \"%.0f\", s}')\"\n";
        jobfile += "nidbapi -d action=checkin -d status=processing --data-urlencode \"message=Checking for completed files\"\n";

        /* check for completed files */
        QStringList completefiles;
        for (int i=0; i<p.completeFiles.size(); i++) {
            QString f = p.completeFiles[i].trimmed();
            if (f != "")
                completefiles << ShellQuote(f);
        }
        jobfile += "iscomplete=1\n";
        jobfile += "for f in " + completefiles.join(" ") + "; do\n";
        jobfile += "    [ -e " + ShellQuote(analysispath) + "/\"$f\" ] || { iscomplete=0; break; }\n";
        jobfile += "done\n";
        jobfile += QString("nidbapi -d action=setcomplete -d \"iscomplete=$iscomplete\"\n");
        if (runsupplement) {
            jobfile += QString("nidbapi -d action=checkin -d status=completesupplement --data-urlencode \"message=Supplement processing complete\"\n");
        }
        else {
            jobfile += QString("nidbapi -d action=checkin -d status=complete --data-urlencode \"message=Cluster processing complete\"\n");
        }
        jobfile += "chmod -Rf 777 " + ShellQuote(analysispath) + "\n";
    }

    /* write out the file */
    QFile f(jobfilename);
    if (f.open(QIODevice::WriteOnly | QIODevice::Text)) {
        QTextStream fs(&f);
        fs << jobfile;
        f.close();
        n->Log("Wrote job file [" + jobfilename + "]", __FUNCTION__);
        return true;
    }
    else {
        n->Log("Could not write the file [" + jobfilename + "]", __FUNCTION__);
        return false;
    }
}


/* ---------------------------------------------------------- */
/* --------- GetStudyToDoList ------------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Get a list of studyRowIDs that should be processed
 * @param pipelineid the pipelineRowID
 * @param modality the primary modality of the study
 * @param depend
 * @param groupids QString containing a comma separated list of groups for this pipeline
 * @param runnum
 * @return
 */
QList<int> modulePipeline::GetStudyToDoList(int pipelineid, QString modality, int depend, QList<int> groupids, QList<int> projectids, qint64 &runnum) {

    QSqlQuery q;

    qint64 numInitial(0);
    int numRerun(0);
    int numSupplement(0);
    QList<int> studyIDToDoList;
    QStringList rerunStudyList;
    QStringList supplementStudyList;
    QStringList normalStudyList;
    QString m;

    pipeline p(n);
    p.searchPipelineRowID = pipelineid;
    p.Load();

    /* run some checks first */
    if (!p.isValid()) {
        m = QString("Pipeline was not valid [%1]").arg(p.msg);
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
        return studyIDToDoList;
    }

    if (modality.trimmed() == "") {
        m = QString("Pipeline modality was blank. Cannot run pipeline without a primary modality in the data specification");
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
        return studyIDToDoList;
    }

    /*
     * Subtractive search (list is narrowed down at each step, only remaining studies are analyzed)
     * A1) All studies that do not have an entry in the analysis table
     * A2) Studies with a parent dependency
     * A3) Studies in the group(s)
     * A4) Studies in the project(s)

     * Additive search (analysis will always run if found):
     * B1) Studies that need results re-run
     * B2) Studies that need supplement run
     *
     * This could all be done in SQL with joins, but this method is easier to debug and
     * gives the row counts at each step. It's easier for the user to interpret
     */

    /* A1 - all studies that do not have an entry in the analysis table */
    q.prepare("select a.study_id from studies a left join enrollment b on a.enrollment_id = b.enrollment_id left join subjects c on b.subject_id = c.subject_id where a.study_id not in (select study_id from analysis where pipeline_id = :pipelineid) and (a.study_datetime < date_sub(now(), interval 6 hour)) and a.study_modality = :modality and c.isactive = 1 order by a.study_datetime desc");
    q.bindValue(":pipelineid", pipelineid);
    q.bindValue(":modality", modality);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    m = QString("Step A1 - SQL returned %1 studies").arg(q.size());
    RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

    if (q.size() > 0) {
        while (q.next()) {
            int studyRowID = q.value("study_id").toInt();
            studyIDToDoList.append(studyRowID);
        }
    }
    m = QString("Step A1 - Found %1 global studies (valid study *and* older than 6 hours *and* does not have an existing analysis for this pipeline)").arg(studyIDToDoList.size());
    RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

    if (studyIDToDoList.size() > 50) {
        m = QString("Step A1 - Study list [greater than 50, not displaying full list of studies]");
    }
    else {
        m = QString("Step A1 - Study list [" + GetUIDStudyNumListByStudyIDs(studyIDToDoList).join(", ") + "]");
    }
    RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

    /* A2 - find studies in the specified parent dependency */
    if (depend >= 0) {
        QList<int> dependencyStudyRowIDs;
        if (p.depLevel == "subject") {

            /* need list of all studies that have a SUBJECT who has completed at least one analysis for the parent pipeline... */
            /* *** this option must be used with a group *** to further narrow down the number of analyzed studies */

            /* this function just needs to determine "Is there is a completed parent pipeline within this subject?", if yes, then this study is valid to analyze
             *  and the actual parent study to be copied will be determined later */

            /* find all SUBJECTS that have completed the dependency ... */
            QList<int> tmpSubjectRowIDs;
            q.prepare("select distinct(c.subject_id) from analysis a left join studies b on a.study_id = b.study_id left join enrollment c on b.enrollment_id = c.enrollment_id where (a.pipeline_id = :depend and a.analysis_status = 'complete' and (a.analysis_isbad <> 1 or a.analysis_isbad is null))");
            q.bindValue(":depend", depend);
            n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
            if (q.size() > 0) {
                while (q.next()) {
                    tmpSubjectRowIDs.append(q.value("subject_id").toInt());
                }
            }

            if (tmpSubjectRowIDs.size() > 0) {
                /* ... find all studies for those subjects, because now all of these studies are valid because the SUBJECT has at least one study that has run through a parent pipeline */
                q.prepare("select a.study_id from studies a left join enrollment b on a.enrollment_id = b.enrollment_id where b.subject_id in (" + JoinIntArray(tmpSubjectRowIDs, ", ") + ")");
                n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
                if (q.size() > 0) {
                    while (q.next()) {
                        dependencyStudyRowIDs.append(q.value("study_id").toInt());
                    }
                }
            }

        }
        else {
            /* find all studies that have a parent STUDY analysis completed */
            q.prepare("select a.study_id from analysis a left join studies b on a.study_id = b.study_id where (a.pipeline_id = :depend and a.analysis_status = 'complete' and (a.analysis_isbad <> 1 or a.analysis_isbad is null))");
            q.bindValue(":depend", depend);
            n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
            if (q.size() > 0) {
                while (q.next()) {
                    int studyRowID = q.value("study_id").toInt();
                    dependencyStudyRowIDs.append(studyRowID);
                }
            }
        }

        m = QString("Step A2 - Found %1 studies in the specified dependency (matching on the %2 level)").arg(dependencyStudyRowIDs.size()).arg(p.depLevel);
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        if (dependencyStudyRowIDs.size() > 50) {
            m = QString("Studies at the beginning of step A2 - [study list greater than 50, not displaying full list of studies]");
        }
        else {
            m = QString("Studies at the beginning of step A2 [" + GetUIDStudyNumListByStudyIDs(dependencyStudyRowIDs).join(", ") + "]");
        }

        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        /* find an intersection between the lists */
        QSet<int> set1(studyIDToDoList.begin(), studyIDToDoList.end());
        QSet<int> set2(dependencyStudyRowIDs.begin(), dependencyStudyRowIDs.end());
        QSet<int> intersection = set1.intersect(set2);

        m = QString("Global studyID list (step A1) contains %1 studies, and dependency list (step A2) contains %2 studies. The intersection of these sets yields %3 studies to be analyzed").arg(studyIDToDoList.size()).arg(dependencyStudyRowIDs.size()).arg(intersection.size());
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        studyIDToDoList = QList<int>(intersection.begin(), intersection.end());

        if (studyIDToDoList.size() > 50) {
            m = QString("Studies at the end of step A2 - [study list greater than 50, not displaying full list of studies]");
        }
        else {
            m = QString("Studies at the end of step A2 [" + GetUIDStudyNumListByStudyIDs(studyIDToDoList).join(", ") + "]");
        }

        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
    }
    else {
        m = "Step A2 - No parent pipelines (dependencies) defined";
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
    }

    /* A3 - find studies from above that match the specified group(s) */
    if (groupids.size() > 0) {
        QList<int> groupStudyRowIDs;
        q.prepare("select data_id from group_data where group_id in (" + JoinIntArray(groupids, ",") + ")");
        n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            while (q.next()) {
                int studyRowID = q.value("data_id").toInt();
                groupStudyRowIDs.append(studyRowID);
            }
        }
        m = QString("Step A3 - Found %1 studies from the specified group(s)").arg(groupStudyRowIDs.size());
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        if (groupStudyRowIDs.size() > 50) {
            m = QString("Studies at the beginning of step A3 - [study list greater than 50, not displaying full list of studies]");
        }
        else {
            m = QString("Studies at the beginning of step A3 [" + GetUIDStudyNumListByStudyIDs(groupStudyRowIDs).join(", ") + "]");
        }
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        /* find an intersection between the lists */
        QSet<int> set1(studyIDToDoList.begin(), studyIDToDoList.end());
        QSet<int> set2(groupStudyRowIDs.begin(), groupStudyRowIDs.end());
        QSet<int> intersection = set1.intersect(set2);

        m = QString("Global studyID list (step A1 and A2) contains %1 studies, and group(s) list (step A3) contains %2 studies. Intersection of these sets yields %3 studies to be analyzed").arg(studyIDToDoList.size()).arg(groupStudyRowIDs.size()).arg(intersection.size());
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        studyIDToDoList = QList<int>(intersection.begin(), intersection.end());

        if (studyIDToDoList.size() > 50) {
            m = QString("Studies at the end of step A3 - [study list greater than 50, not displaying full list of studies]");
        }
        else {
            m = QString("Studies at the end of step A3 [" + GetUIDStudyNumListByStudyIDs(studyIDToDoList).join(", ") + "]");
        }
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
    }
    else {
        m = "Step A3 - No groups defined";
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
    }

    /* A4 - find studies from above that match the specified projects(s) */
    if (projectids.size() > 0) {
        QList<int> projectStudyRowIDs;

        /* get list of studies within the specified projects */
        q.prepare("select a.study_id from studies a left join enrollment b on a.enrollment_id = b.enrollment_id left join projects c on b.project_id = c.project_id left join subjects d on d.subject_id = b.subject_id where c.project_id in (" + JoinIntArray(projectids, ",") + ") and a.study_modality = :modality order by d.uid asc, a.study_modality asc");
        q.bindValue(":modality", modality);
        n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            while (q.next()) {
                int studyRowID = q.value("study_id").toInt();
                projectStudyRowIDs.append(studyRowID);
            }
        }
        m = QString("Step A4 - Found %1 studies from the specified project(s)").arg(projectStudyRowIDs.size());
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        if (projectStudyRowIDs.size() > 50) {
            m = QString("Studies at the beginning of step A4 - [study list greater than 50, not displaying full list of studies]");
        }
        else {
            m = QString("Studies at the beginning of step A4 [" + GetUIDStudyNumListByStudyIDs(projectStudyRowIDs).join(", ") + "]");
        }
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        /* find an intersection between the lists */
        QSet<int> set1(studyIDToDoList.begin(), studyIDToDoList.end());
        QSet<int> set2(projectStudyRowIDs.begin(), projectStudyRowIDs.end());
        QSet<int> intersection = set1.intersect(set2);

        m = QString("Previous studyID lists (steps A1, A2, A3) contain %1 studies, and project(s) list (step A4) contains %2 studies. Intersection of these sets yields %3 studies to be analyzed").arg(studyIDToDoList.size()).arg(projectStudyRowIDs.size()).arg(intersection.size());
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));

        studyIDToDoList = QList<int>(intersection.begin(), intersection.end());

        if (studyIDToDoList.size() > 50) {
            m = QString("Studies at the end of step A4 - [study list greater than 50, not displaying full list of studies]");
        }
        else {
            m = QString("Studies at the end of step A4 [" + GetUIDStudyNumListByStudyIDs(studyIDToDoList).join(", ") + "]");
        }
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
    }
    else {
        m = "Step A4 - No projects defined";
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
    }

    numInitial = studyIDToDoList.size();

    /* step B1 - find only the studies that need to have their results RERUN */
    q.prepare("select study_id from studies where study_id in (select study_id from analysis where pipeline_id = :pipelineid and analysis_rerunresults = 1 and analysis_status = 'complete' and (analysis_isbad <> 1 or analysis_isbad is null)) order by study_datetime desc");
    q.bindValue(":pipelineid", pipelineid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        while (q.next()) {
            int studyid = q.value("study_id").toInt();
            studyIDToDoList.append(studyid);
            //rerunStudyList << QString("%1%2").arg(q.value("uid").toString().replace('\u0000', "")).arg(q.value("study_num").toString());
            numRerun++;
        }
        m = n->Log(QString("Step B1 - Found %1 studies marked to have results re-run").arg(numRerun), __FUNCTION__);
        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", QString("Found %1 studies to have results rerun [" + rerunStudyList.join(", ") + "]").arg(rerunStudyList.size()));
    }
    else
        n->Log("Step B1 - No studies marked to have results rerun", __FUNCTION__);

    /* step B2 - find only the studies that need to have their SUPPLEMENTs run */
    q.prepare("select study_id from studies where study_id in (select study_id from analysis where pipeline_id = :pipelineid and analysis_runsupplement = 1 and analysis_status = 'complete' and (analysis_isbad <> 1 or analysis_isbad is null)) order by study_datetime desc");
    q.bindValue(":pipelineid", pipelineid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.size() > 0) {
        while (q.next()) {
            int studyid = q.value("study_id").toInt();
            studyIDToDoList.append(studyid);
            //supplementStudyList << QString("%1%2").arg(q.value("uid").toString().replace('\u0000', "")).arg(q.value("study_num").toString());
            numSupplement++;
        }
        // TO-DO, fix this log message
        //m = QString("Step B2 - Found %1 studies marked to have supplement commands run. Studies [%2]").arg(numSupplement).arg(supplementStudyList.join(", "));

        RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__));
    }
    else
        n->Log("Step B2 - No studies marked to have supplment run", __FUNCTION__);

    /* step C - end result */
    m = QString("Step C - Found %1 studies that met criteria to be analyzed (%2 not yet analyzed,   %3 flagged to be rerun,   %4 flagged for supplement run)").arg(studyIDToDoList.size()).arg(numInitial).arg(numRerun).arg(numSupplement);
    RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__) );

    if (studyIDToDoList.size() > 50) {
        m = "Studies after selection [list is greater than 50, not displaying full list]";
    }
    else {
        m = "Studies after selection [" + GetUIDStudyNumListByStudyIDs(studyIDToDoList).join(", ") + "]";
    }
    RecordPipelineEvent(pipelineid, runnum, -1, "getStudyToDoList", n->Log(m, __FUNCTION__) );

    return studyIDToDoList;
}


/* ---------------------------------------------------------- */
/* --------- RecordPipelineEvent ---------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief Record a pipeline event, also add the message to the logfile
 * @param pipelineid The pipelineRowID
 * @param runnum The run number
 * @param analysisid The analysisRowID
 * @param event One of the possible events
 * @param message The message accompanying the event
 */
void modulePipeline::RecordPipelineEvent(int pipelineid, qint64 &runnum, qint64 analysisid, QString event, QString message) {

    /* possible events:

        analysisCheckDependency
        analysisCopyParent
        analysisCreateDir
        analysisErrorCreatePath
        analysisExists
        analysisGetData
        analysisOkToSubmit
        analysisReRunResults
        analysisRunSupplement
        errorNoDataSteps
        errorNoMaxConcurrentJobs
        errorNoParentPipeline
        errorNoPipelineSteps
        errorNoQueue
        errorNoSubmitHost
        errorNotEnoughSpace
        errorSubmitAnalysis
        getDataSteps
        getPipelineSteps
        getStudyToDoList
        maxJobsReached
        pipelineDisabled
        pipelineFinished
        pipelineModuleDisabled
        pipelineStarted
        submitAnalysis

    */

    QSqlQuery q;
    pipeline p(n);
    p.searchPipelineRowID = pipelineid;
    p.Load();

    if (event == "pipelineStarted") {
        q.prepare("select max(run_num) 'max' from pipeline_history where pipeline_id = :pipelineid");
        q.bindValue(":pipelineid", pipelineid);
        n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            q.first();
            runnum = q.value("max").toInt() + 1;
        }
        else {
            runnum = 0;
        }
    }

    /* do an insert */
    if (analysisid > 0) {
        q.prepare("insert into pipeline_history (run_num, pipeline_id, pipeline_version, analysis_id, pipeline_event, event_message) values (:runnum, :pipelineid, :version, :analysisid, :event, :msg)");
        q.bindValue(":analysisid", analysisid);
    }
    else {
        q.prepare("insert into pipeline_history (run_num, pipeline_id, pipeline_version, pipeline_event, event_message) values (:runnum, :pipelineid, :version, :event, :msg)");
    }
    q.bindValue(":runnum", runnum);
    q.bindValue(":pipelineid", pipelineid);
    q.bindValue(":version", p.version);
    q.bindValue(":event", event);
    q.bindValue(":msg", message);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}


/* ---------------------------------------------------------- */
/* --------- ClearPipelineHistory --------------------------- */
/* ---------------------------------------------------------- */
void modulePipeline::ClearPipelineHistory() {
    QSqlQuery q;

    /* delete all pipeline_history events older than 2 days */
    q.prepare("delete from pipeline_history where event_datetime < date_add(now(), interval -2 day)");
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);

    n->Debug(QString("Deleted %1 pipeline_history rows older than two days").arg(q.numRowsAffected()), __FUNCTION__);
}


/* ---------------------------------------------------------- */
/* --------- GetAnalysisLocalPath --------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief modulePipeline::GetAnalysisLocalPath - get the analysis path as seen by NiDB
 * @param dirStructureCode
 * @return the path
 */
QString modulePipeline::GetAnalysisLocalPath(QString dirStructureCode, QString pipelineName, QString UID, int studyNum) {
    QSqlQuery q;
    QString path;
    QChar dirtype;

    if (dirStructureCode == "b") {
        path = n->cfg["analysisdirb"];
        dirtype = 'b';
    }
    else if (IsInt(dirStructureCode)) {
        q.prepare("select * from analysisdirs where analysisdir_id = :dir");
        q.bindValue(":dir", dirStructureCode);
        n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            q.first();
            path = q.value("nidbpath").toString();
            QString dirformat = q.value("dirformat").toString();
            if (dirformat == "uidfirst")
                dirtype = 'a';
            else
                dirtype = 'b';
        }
        else {
            path = n->cfg["analysisdir"];
            dirtype = 'a';
            n->Log(QString("analysisdir [%1] not found in database. Using default path instead [%2]").arg(dirStructureCode).arg(path));
        }
    }
    else {
        path = n->cfg["analysisdir"];
        dirtype = 'a';
    }

    if ((pipelineName != "") && (UID != "") && (studyNum > -1)) {
        if (dirtype == 'a') {
            path = QString("%1/%2/%3/%4").arg(path).arg(UID).arg(studyNum).arg(pipelineName);
        }
        else {
            path = QString("%1/%2/%3/%4").arg(path).arg(pipelineName).arg(UID).arg(studyNum);
        }
    }

    return path;
}


/* ---------------------------------------------------------- */
/* --------- GetAnalysisClusterPath ------------------------- */
/* ---------------------------------------------------------- */
/**
 * @brief modulePipeline::GetAnalysisClusterPath - get the analysis base path as see by the cluster
 * @param dirStructure
 * @return the path
 */
QString modulePipeline::GetAnalysisClusterPath(QString dirStructureCode, QString pipelineName, QString UID, int studyNum) {
    QSqlQuery q;
    QString path;
    QChar dirtype;

    if (dirStructureCode == "b") {
        path = n->cfg["clusteranalysisdirb"];
        dirtype = 'b';
    }
    else if (IsInt(dirStructureCode)) {
        q.prepare("select * from analysisdirs where analysisdir_id = :dir");
        q.bindValue(":dir", dirStructureCode);
        n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        if (q.size() > 0) {
            q.first();
            path = q.value("clusterpath").toString();
            QString dirformat = q.value("dirformat").toString();
            if (dirformat == "uidfirst")
                dirtype = 'a';
            else
                dirtype = 'b';
        }
    }
    else {
        path = n->cfg["clusteranalysisdir"];
        dirtype = 'a';
    }

    if ((pipelineName != "") && (UID != "") && (studyNum > -1)) {
        if (dirtype == 'a') {
            path = QString("%1/%2/%3/%4").arg(path).arg(UID).arg(studyNum).arg(pipelineName);
        }
        else {
            path = QString("%1/%2/%3/%4").arg(path).arg(pipelineName).arg(UID).arg(studyNum);
        }
    }

    return path;
}


/* ---------------------------------------------------------- */
/* --------- DisablePipeline -------------------------------- */
/* ---------------------------------------------------------- */
void modulePipeline::DisablePipeline(int pipelineid) {
    QSqlQuery q;
    q.prepare("update pipelines set pipeline_enabled = 0 where pipeline_id = :pid");
    q.bindValue(":pid", pipelineid);
    n->SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
}

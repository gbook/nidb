/* ------------------------------------------------------------------------------
  Squirrel study.h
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

#ifndef SQUIRRELSTUDY_H
#define SQUIRRELSTUDY_H
#include <QtSql>
#include "partialdate.h"
#include <QString>
#include <QDateTime>
#include <QJsonObject>
#include <QJsonArray>
#include "squirrelSeries.h"
#include "squirrelAnalysis.h"
#include "squirrelTypes.h"

/**
 * @brief The study class
 *
 * provides details of a study
 */
class squirrelStudy
{
public:
    squirrelStudy(QString dbID);

    QHash<QString, QString> GetData(DatasetType d);
    QJsonObject ToJSON();
    QList<QPair<QString,QString>> GetStagedFileList();
    QString Error() { return err; }
    QString GetDatabaseUUID() { return databaseUUID; }
    QString PrintStudy(PrintFormat p);
    QString PrintTree(bool isLast);
    QString VirtualPath();
    bool Get();               /* gets the object data from the database */
    bool Remove();
    bool Store();             /* saves the object data from this object into the database */
    bool Store(QSqlQuery &q); /* insert using a pre-prepared query (bulk load) */
    void Populate(const QSqlQuery &q); /* populate fields from an already-executed SELECT * row */
    bool Validate();          /* checks the object's fields, and populates msg with the reason(s) it is invalid */
    bool isValid() { return Validate(); }
    int GetNextSeriesNumber();
    qint64 GetObjectID() { return objectID; }
    void SetDatabaseUUID(QString dbID) { databaseUUID = dbID; }
    void SetDebug(bool d) { debug = d; }
    void SetDirFormat(QString subject_DirFormat, QString study_DirFormat, QString series_DirFormat = "orig") {subjectDirFormat = subject_DirFormat; studyDirFormat = study_DirFormat; seriesDirFormat = series_DirFormat; }
    void SetObjectID(qint64 id) { objectID = id; }

    qint64 subjectRowID = -1;
    QString parentSubjectID;       /*!< cached parent subject ID string (avoids DB lookup in VirtualPath) */
    int parentSubjectSeqNum = -1;  /*!< cached parent subject sequence number (-1 = not set) */

    QString msg;            /*!< reason(s) the object is invalid, set by Validate(). Blank if the object is valid */

    /* JSON elements */

    /* dates and datetimes are QStrings in PartialDate's canonical form (see partialdate.h) */    QString   DateTime;     /*!< start datetime of the study */
    QString Description;    /*!< Description of the imaging study */
    QString Equipment;      /*!< Equipment the study was run on */
    QString Modality;       /*!< study modality */
    QString Notes;
    QString StudyUID;       /*!< DICOM StudyInstanceUID */
    QString VisitType;      /*!< Description of the visit, eg. pre, post */
    double AgeAtStudy;      /*!< age in years at the time of the study */
    double Height;          /*!< height in meters */
    double Weight;          /*!< weight in kg */
    int DayNumber;          /*!< Day number for repeated studies or clinical trials. eg. 6 for 'day 6' */
    int SequenceNumber;
    int StudyNumber;        /*!< Unique study number. Must be unique within the subject */
    int TimePoint;          /*!< Ordinal time point for repeated studies. eg. 3 for the 3rd consecutive imaging study */

    /* lib variables */
    QList<squirrelSeries> seriesList; /*!< List of series attached to this study */
    QList<squirrelAnalysis> analysisList; /*!< List of analyses attached to this study */

private:
    void LogInvalid(QString func);

    QString databaseUUID;
    QString err;
    QString studyDirFormat;
    QString subjectDirFormat;
    QString seriesDirFormat = "orig";  /*!< passed down to child series */
    bool debug;
    bool valid;
    bool removed; /* true once Remove() has deleted this object from the database */
    qint64 objectID;
};

#endif // SQUIRRELSTUDY_H

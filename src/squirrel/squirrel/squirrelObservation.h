/* ------------------------------------------------------------------------------
  Squirrel observation.h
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

#ifndef SQUIRRELOBSERVATION_H
#define SQUIRRELOBSERVATION_H
#include <QtSql>
#include "partialdate.h"
#include <QString>
#include <QDateTime>
#include <QJsonObject>
#include <QJsonArray>
#include "squirrelTypes.h"

/**
 * @brief The observation class
 */
class squirrelObservation
{
public:
    squirrelObservation(QString dbID);

    QHash<QString, QString> GetData(DatasetType d);
    QJsonObject ToJSON();
    QString Error() { return err; }
    QString GetDatabaseUUID() { return databaseUUID; }
    QString PrintObservation();
    bool Get();               /* gets the object data from the database */
    bool Store();             /* saves the object data from this object into the database */
    bool Store(QSqlQuery &q); /* insert using a pre-prepared query (bulk load) */
    void Populate(const QSqlQuery &q); /* populate fields from an already-executed SELECT * row */
    bool isValid() { return valid; }
    qint64 GetObjectID() { return objectID; }
    void SetDatabaseUUID(QString dbID) { databaseUUID = dbID; }
    void SetObjectID(qint64 id) { objectID = id; }

    qint64 subjectRowID = -1;

    /* JSON elements */

    /* dates and datetimes are QStrings in PartialDate's canonical form (see partialdate.h) */    QString   DateEnd;          /*!< end date of the observationment */
    QString   DateRecordCreate; /*!< date the record was created */
    QString   DateRecordEntry;  /*!< date the record was entered */
    QString   DateRecordModify; /*!< date the record was modified */
    QString   DateStart;        /*!< start date of the observationment (required) */
    int SequenceNumber = 0;     /*!< order within the subject, assigned when stored; identifies the row (names and dates need not be unique) */
    QString Description;        /*!< extended observationment description */
    QString InstrumentName;     /*!< name of the instrument (test, assessment, etc) from which this observation came */
    QString ObservationName;    /*!< observation name (required) */
    QString ObservationType;    /*!< type hint for the value: 'int', 'double', 'string', or 'timeseries' */
    QString Notes;              /*!< notes about the observation */
    QString Rater;              /*!< name or username of the person who rated the observation */
    QString Value;              /*!< value, in string or number stored as a string */
    double Duration = 0.0;            /*!< duration of the observation, in seconds */

private:
    bool valid = false;
    QString err;
    qint64 objectID = -1;
    QString databaseUUID;
};

#endif // SQUIRRELOBSERVATION_H

/* ------------------------------------------------------------------------------
  Squirrel Intervention.h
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

#ifndef SQUIRRELINTERVENTION_H
#define SQUIRRELINTERVENTION_H
#include <QtSql>
#include "partialdate.h"
#include <QDateTime>
#include <QString>
#include <QJsonObject>
#include <QJsonArray>
#include "squirrelTypes.h"

/**
 * @brief The Intervention class
 *
 * Most string fields are freeform, and not all are required
 */
class squirrelIntervention
{
public:
    squirrelIntervention(QString dbID);

    QHash<QString, QString> GetData(DatasetType d);
    QJsonObject ToJSON();
    QString PrintIntervention();
    bool Get();               /* gets the object data from the database */
    bool Store();             /* saves the object data from this object into the database */
    bool Store(QSqlQuery &q); /* insert using a pre-prepared query (bulk load) */
    void Populate(const QSqlQuery &q); /* populate fields from an already-executed SELECT * row */
    bool isValid() { return valid; }
    QString Error() { return err; }
    qint64 GetObjectID() { return objectID; }
    void SetObjectID(qint64 id) { objectID = id; }
    QString GetDatabaseUUID() { return databaseUUID; }
    void SetDatabaseUUID(QString dbID) { databaseUUID = dbID; }

    /* squirrel database variables */
    qint64 subjectRowID = -1;        /*!< database row ID of the parent object */

    /* JSON elements */

    /* dates and datetimes are QStrings in PartialDate's canonical form (see partialdate.h) */    QString   DateEnd;           /*!< Intervention end date */
    QString   DateRecordCreate;  /*!< date the record was created */
    QString   DateRecordEntry;   /*!< date the record was entered */
    QString   DateRecordModify;  /*!< date the record was modified */
    QString   DateStart;         /*!< Intervention start date (required) */
    int SequenceNumber = 0;     /*!< order within the subject, assigned when stored; identifies the row (names and dates need not be unique) */
    QString AdministrationRoute; /*!< Intervention delivery route (oral, IV, IM, etc) */
    QString Description;         /*!< longer description of the Intervention and dosing */
    QString DoseFrequency;       /*!< string representation of dose frequency, ie '2 tablets daily' */
    QString DoseKey;             /*!< for clinical trials, the dose key */
    QString DoseString;          /*!< full dose string (example "tylenol 325mg twice daily by mouth") */
    QString DoseUnit;            /*!< mg, g, ml, tablets, etc */
    QString FrequencyModifier;   /*!< frequency modifier, eg 'every', 'as needed' */
    QString FrequencyUnit;       /*!< frequency unit, eg 'hour', 'day', 'week' */
    QString InterventionClass;   /*!< Intervention class (drug class) */
    QString InterventionName;    /*!< Intervention name (required) */
    QString Notes;               /*!< freeform field for notes */
    QString Rater;               /*!< rater/experimenter/prescriber */
    double DoseAmount = 0.0;           /*!< dose amount (required) */
    double FrequencyValue = 0.0; /*!< frequency value, eg 6 for 'every 6 hours' */

private:
    bool valid = false;
    QString err;
    qint64 objectID = -1;
    QString databaseUUID;
};

#endif // SQUIRRELINTERVENTION_H

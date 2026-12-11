/* ------------------------------------------------------------------------------
  Squirrel observation.cpp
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

#include "squirrelObservation.h"
#include "utils.h"
#include "squirrel.h"

squirrelObservation::squirrelObservation(QString dbID)
{
    databaseUUID = dbID;
}


void squirrelObservation::Populate(const QSqlQuery &q) {
    objectID       = q.value("ObservationRowID").toLongLong();
    subjectRowID   = q.value("SubjectRowID").toLongLong();
    ObservationName  = q.value("ObservationName").toString();
    ObservationType  = q.value("ObservationType").toString();
    DateStart        = PartialDate::Normalize(q.value("DateStart").toString());
    SequenceNumber   = q.value("SequenceNumber").toInt();
    DateEnd          = PartialDate::Normalize(q.value("DateEnd").toString());
    InstrumentName   = q.value("InstrumentName").toString();
    Rater            = q.value("Rater").toString();
    Notes            = q.value("Notes").toString();
    Value            = q.value("Value").toString();
    Description      = q.value("Description").toString();
    Duration         = q.value("Duration").toLongLong();
    DateRecordCreate = PartialDate::Normalize(q.value("DateRecordCreate").toString());
    DateRecordEntry  = PartialDate::Normalize(q.value("DateRecordEntry").toString());
    DateRecordModify = PartialDate::Normalize(q.value("DateRecordModify").toString());
    valid = true;
}


/* ------------------------------------------------------------ */
/* ----- Get -------------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief squirrelObservation::Get
 * @return true if successful
 *
 * This function will attempt to load the observation data from
 * the database. The observationRowID must be set before calling
 * this function. If the object exists in the DB, it will return true.
 * Otherwise it will return false.
 */
bool squirrelObservation::Get() {
    if (objectID < 0) {
        valid = false;
        err = "objectID is not set";
        return false;
    }
    QSqlQuery q(QSqlDatabase::database(databaseUUID));
    q.prepare("select * from Observation where ObservationRowID = :id");
    q.bindValue(":id", objectID);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    if (q.next()) {
        Populate(q);
        return true;
    }
    else {
        valid = false;
        err = "objectID not found in database";
        return false;
    }
}


/* ------------------------------------------------------------ */
/* ----- Store ------------------------------------------------ */
/* ------------------------------------------------------------ */
/**
 * @brief squirrelObservation::Store
 * @return true if successful
 *
 * This function will attempt to load the observation data from
 * the database. The observationRowID must be set before calling
 * this function. If the object exists in the DB, it will return true.
 * Otherwise it will return false.
 */
bool squirrelObservation::Store() {
    QSqlQuery q(QSqlDatabase::database(databaseUUID));

    /* insert if the object doesn't exist ... */
    if (objectID < 0) {
        q.prepare("insert into Observation (SubjectRowID, ObservationName, ObservationType, DateStart, DateEnd, InstrumentName, Rater, Notes, Value, Duration, DateRecordCreate, DateRecordEntry, DateRecordModify, Description, SequenceNumber) values (:SubjectRowID, :ObservationName, :ObservationType, :DateStart, :DateEnd, :InstrumentName, :Rater, :Notes, :Value, :Duration, :DateRecordCreate, :DateRecordEntry, :DateRecordModify, :Description, (select coalesce(max(SequenceNumber), 0) + 1 from Observation where SubjectRowID = :SeqSubjectRowID))");
        q.bindValue(":SubjectRowID", subjectRowID);
        q.bindValue(":SeqSubjectRowID", subjectRowID);   /* next sequence number within the subject */
        q.bindValue(":ObservationName", ObservationName);
        q.bindValue(":ObservationType", ObservationType);
        q.bindValue(":DateStart", DateStart);
        q.bindValue(":DateEnd", DateEnd);
        q.bindValue(":InstrumentName", InstrumentName);
        q.bindValue(":Rater", Rater);
        q.bindValue(":Notes", Notes);
        q.bindValue(":Value", Value);
        q.bindValue(":Duration", Duration);
        q.bindValue(":DateRecordCreate", DateRecordCreate);
        q.bindValue(":DateRecordEntry", DateRecordEntry);
        q.bindValue(":DateRecordModify", DateRecordModify);
        q.bindValue(":Description", Description);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
        objectID = q.lastInsertId().toLongLong();
    }
    /* ... otherwise update */
    else {
        q.prepare("update Observation set SubjectRowID = :SubjectRowID, ObservationName = :ObservationName, ObservationType = :ObservationType, DateStart = :DateStart, DateEnd = :DateEnd, InstrumentName = :InstrumentName, Rater = :Rater, Notes = :Notes, Value = :Value, Duration = :Duration, DateRecordCreate = :DateRecordCreate, DateRecordEntry = :DateRecordEntry, DateRecordModify = :DateRecordModify, Description = :Description where ObservationRowID = :id");
        q.bindValue(":id", objectID);
        q.bindValue(":SubjectRowID", subjectRowID);
        q.bindValue(":ObservationName", ObservationName);
        q.bindValue(":ObservationType", ObservationType);
        q.bindValue(":DateStart", DateStart);
        q.bindValue(":DateEnd", DateEnd);
        q.bindValue(":InstrumentName", InstrumentName);
        q.bindValue(":Rater", Rater);
        q.bindValue(":Notes", Notes);
        q.bindValue(":Value", Value);
        q.bindValue(":Duration", Duration);
        q.bindValue(":DateRecordCreate", DateRecordCreate);
        q.bindValue(":DateRecordEntry", DateRecordEntry);
        q.bindValue(":DateRecordModify", DateRecordModify);
        q.bindValue(":Description", Description);
        utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    }

    return true;
}


/* ------------------------------------------------------------ */
/* ----- Store (bulk insert) ---------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Bind this observation's values to a pre-prepared bulk-insert query and execute it
 * @param q a QSqlQuery prepared with the appropriate INSERT statement
 * @return true if successful
 */
bool squirrelObservation::Store(QSqlQuery &q) {
    q.bindValue(":SubjectRowID", subjectRowID);
    q.bindValue(":SeqSubjectRowID", subjectRowID);   /* next sequence number within the subject */
    q.bindValue(":ObservationName", ObservationName);
    q.bindValue(":ObservationType", ObservationType);
    q.bindValue(":DateStart", DateStart);
    q.bindValue(":DateEnd", DateEnd);
    q.bindValue(":InstrumentName", InstrumentName);
    q.bindValue(":Rater", Rater);
    q.bindValue(":Notes", Notes);
    q.bindValue(":Value", Value);
    q.bindValue(":Duration", Duration);
    q.bindValue(":DateRecordCreate", DateRecordCreate);
    q.bindValue(":DateRecordEntry", DateRecordEntry);
    q.bindValue(":DateRecordModify", DateRecordModify);
    q.bindValue(":Description", Description);
    utils::SQLQuery(q, __FUNCTION__, __FILE__, __LINE__);
    objectID = q.lastInsertId().toLongLong();
    return true;
}


/* ------------------------------------------------------------ */
/* ----- ToJSON ----------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Return a JSON object representing this observation
 * @return QJsonObject containing all observation fields
 */
QJsonObject squirrelObservation::ToJSON() {
    QJsonObject json;

    json["DateEnd"] = DateEnd;
    json["DateRecordCreate"] = DateRecordCreate;
    json["DateRecordEntry"] = DateRecordEntry;
    json["DateRecordModify"] = DateRecordModify;
    json["DateStart"] = DateStart;
    json["Description"] = Description;
    json["Duration"] = Duration;
    json["InstrumentName"] = InstrumentName;
    json["ObservationName"] = ObservationName;
    json["ObservationType"] = ObservationType;
    json["Notes"] = Notes;
    json["Rater"] = Rater;
    json["Value"] = Value;

    return json;
}


/* ------------------------------------------------------------ */
/* ----- PrintObservation ------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief squirrelObservation::PrintObservation
 */
QString squirrelObservation::PrintObservation() {
    QString str;

    str += utils::Print(QString("\t\t\tMEASURE\tName [%1]\tType [%2]\tDateStart [%3]\tDateEnd [%4]\tInstrumentName [%5]\tRater [%6]\tNotes [%7]\tValue [%8]\tDescription [%9]").arg(ObservationName).arg(ObservationType).arg(DateStart).arg(DateEnd).arg(InstrumentName).arg(Rater).arg(Notes).arg(Value).arg(Description));

    return str;
}


/* ------------------------------------------------------------ */
/* ----- GetData ---------------------------------------------- */
/* ------------------------------------------------------------ */
/**
 * @brief Return a key/value hash of observation fields for the requested dataset level
 * @param d the dataset detail level (DatasetID, DatasetBasic, or DatasetFull)
 * @return hash of field names to string values
 */
QHash<QString, QString> squirrelObservation::GetData(DatasetType d) {

    QHash<QString, QString> data;


    switch (d) {
    case DatasetID:
        data["Observation.Name"] = ObservationName;
        break;
    case DatasetBasic:
        data["Observation.DateEnd"] = DateEnd;
        data["Observation.Duration"] = QString("%1").arg(Duration);
        data["Observation.InstrumentName"] = InstrumentName;
        data["Observation.ObservationName"] = ObservationName;
        data["Observation.ObservationType"] = ObservationType;
        data["Observation.Value"] = Value;
        break;
    case DatasetFull:
        data["Observation.DateEnd"] = DateEnd;
        data["Observation.DateRecordCreate"] = DateRecordCreate;
        data["Observation.DateRecordEntry"] = DateRecordEntry;
        data["Observation.DateRecordModify"] = DateRecordModify;
        data["Observation.DateStart"] = DateStart;
        data["Observation.Description"] = Description;
        data["Observation.Duration"] = QString("%1").arg(Duration);
        data["Observation.InstrumentName"] = InstrumentName;
        data["Observation.ObservationName"] = ObservationName;
        data["Observation.ObservationType"] = ObservationType;
        data["Observation.Notes"] = Notes;
        data["Observation.Rater"] = Rater;
        data["Observation.Value"] = Value;
        break;
    default:
        break;
    }

    return data;
}

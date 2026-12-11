/* ------------------------------------------------------------------------------
  squirrel-gui objectedit.cpp
  ------------------------------------------------------------------------------ */

#include "objectedit.h"

#include <QUrl>

#include "squirrel.h"

namespace {

QString NumberText(double v) { return QString::number(v, 'g', 12); }

EditField F(const QString &key, const QString &label, const QString &section, FieldType type, const QString &value, const QString &help = QString()) {
    EditField f;
    f.key = key;
    f.label = label;
    f.section = section;
    f.type = type;
    f.value = value;
    f.help = help;
    return f;
}

EditField Choice(const QString &key, const QString &label, const QString &section, const QString &value, const QStringList &choices, bool freeChoice, const QString &help = QString()) {
    EditField f = F(key, label, section, FieldType::Choice, value, help);
    f.choices = choices;
    f.freeChoice = freeChoice;
    return f;
}

} // namespace

/* ------------------------------------------------------------ */
bool LoadObjectEdit(squirrel *sqrl, ObjectEdit &e, QString &m) {
    const QString db = sqrl->GetDatabaseUUID();
    e.path = sqrl->GetPackagePath();
    e.fields.clear();
    e.takenIdentities.clear();
    e.changes.clear();

    switch (e.kind) {
        case NodeKind::Subject: {
            squirrelSubject s(db);
            s.SetObjectID(e.rowID);
            if (!s.Get()) { m = "The subject could not be loaded."; return false; }
            e.subjectID = s.ID;
            e.title = "Subject " + s.ID;
            EditField id = F("SubjectID", "Subject ID", "Subject", FieldType::Text, s.ID, "Must be unique within the package");
            id.identity = true;
            e.fields = {
                id,
                F("AlternateIDs", "Alternate IDs", "Subject", FieldType::List, s.AlternateIDs.join(", "), "Comma separated"),
                F("GUID", "GUID", "Subject", FieldType::Text, s.GUID, "Globally unique identifier, from NDA"),
                Choice("Sex", "Sex", "Demographics", s.Sex, {"", "F", "M", "O", "U"}, true, "Sex at birth"),
                F("Gender", "Gender", "Demographics", FieldType::Text, s.Gender),
                F("DateOfBirth", "Date of birth", "Demographics", FieldType::Date, s.DateOfBirth, "Year only (1990) or year and month (1990-05) if the full date is not known"),
                Choice("Ethnicity1", "Ethnicity", "Demographics", s.Ethnicity1, {"", "hispanic", "non-hispanic"}, true, "NIH defined ethnicity"),
                Choice("Ethnicity2", "Race", "Demographics", s.Ethnicity2, {"", "americanindian", "asian", "black", "hispanic", "islander", "white"}, true, "NIH defined race"),
                F("EnrollmentGroup", "Enrollment group", "Enrollment", FieldType::Text, s.EnrollmentGroup),
                F("EnrollmentStatus", "Enrollment status", "Enrollment", FieldType::Text, s.EnrollmentStatus),
                F("Notes", "Notes", "Notes", FieldType::MultiLine, s.Notes),
            };
            for (squirrelSubject &other : sqrl->GetSubjectList())
                if (other.GetObjectID() != e.rowID)
                    e.takenIdentities << other.ID;
            return true;
        }
        case NodeKind::Study: {
            squirrelStudy st(db);
            st.SetObjectID(e.rowID);
            if (!st.Get()) { m = "The study could not be loaded."; return false; }
            squirrelSubject subj = sqrl->GetSubject(st.subjectRowID);
            e.subjectID = subj.ID;
            e.studyNumber = st.StudyNumber;
            e.title = QString("Study %1 of subject %2").arg(st.StudyNumber).arg(subj.ID);
            EditField num = F("StudyNumber", "Study number", "Study", FieldType::Integer, QString::number(st.StudyNumber), "Must be unique within the subject");
            num.identity = true;
            QStringList modalities{"MR", "CT", "PT", "EEG", "MEG", "ET", "US", "XA", "OT"};
            if (!st.Modality.isEmpty() && !modalities.contains(st.Modality))
                modalities.prepend(st.Modality);
            e.fields = {
                num,
                F("StudyDatetime", "Study date/time", "Study", FieldType::DateTime, st.DateTime),
                Choice("Modality", "Modality", "Study", st.Modality, modalities, true),
                F("Description", "Description", "Study", FieldType::Text, st.Description),
                F("Equipment", "Equipment", "Study", FieldType::Text, st.Equipment, "Equipment the study was collected on"),
                F("StudyUID", "Study UID", "Study", FieldType::Text, st.StudyUID, "DICOM StudyInstanceUID"),
                F("AgeAtStudy", "Age at study", "Subject at the visit", FieldType::Number, NumberText(st.AgeAtStudy), "Years"),
                F("Height", "Height", "Subject at the visit", FieldType::Number, NumberText(st.Height), "Meters"),
                F("Weight", "Weight", "Subject at the visit", FieldType::Number, NumberText(st.Weight), "Kilograms"),
                F("VisitType", "Visit type", "Visit", FieldType::Text, st.VisitType, "For example pre or post"),
                F("DayNumber", "Day number", "Visit", FieldType::Integer, QString::number(st.DayNumber), "Day of this study relative to day 0"),
                F("TimePoint", "Time point", "Visit", FieldType::Integer, QString::number(st.TimePoint), "Ordinal time point, e.g. 3 for the third study"),
                F("Notes", "Notes", "Notes", FieldType::MultiLine, st.Notes),
            };
            for (squirrelStudy &other : sqrl->GetStudyList(st.subjectRowID))
                if (other.GetObjectID() != e.rowID)
                    e.takenIdentities << QString::number(other.StudyNumber);
            return true;
        }
        case NodeKind::Series: {
            squirrelSeries se(db);
            se.SetObjectID(e.rowID);
            if (!se.Get()) { m = "The series could not be loaded."; return false; }
            squirrelStudy st = sqrl->GetStudy(se.studyRowID);
            squirrelSubject subj = sqrl->GetSubject(st.subjectRowID);
            e.subjectID = subj.ID;
            e.studyNumber = st.StudyNumber;
            e.seriesNumber = int(se.SeriesNumber);
            e.title = QString("Series %1 of study %2, subject %3").arg(se.SeriesNumber).arg(st.StudyNumber).arg(subj.ID);
            EditField num = F("SeriesNumber", "Series number", "Series", FieldType::Integer, QString::number(se.SeriesNumber), "Must be unique within the study");
            num.identity = true;
            QStringList experiments{""};
            QString experiment;
            for (squirrelExperiment &x : sqrl->GetExperimentList()) {
                experiments << x.ExperimentName;
                if (x.GetObjectID() == se.experimentRowID)
                    experiment = x.ExperimentName;
            }
            e.fields = {
                num,
                F("SeriesDatetime", "Series date/time", "Series", FieldType::DateTime, se.DateTime),
                F("Description", "Description", "Series", FieldType::Text, se.Description),
                F("Protocol", "Protocol", "Series", FieldType::Text, se.Protocol),
                F("Run", "Run", "Series", FieldType::Integer, QString::number(se.Run), "Order of acquisition among identical series"),
                F("SeriesUID", "Series UID", "Series", FieldType::Text, se.SeriesUID, "DICOM SeriesInstanceUID"),
                Choice("ExperimentName", "Experiment", "Series", experiment, experiments, false, "Links the series to an experiment in this package"),
                F("BidsEntity", "Entity", "BIDS", FieldType::Text, se.BidsEntity, "anat, func, dwi, ..."),
                F("BidsSuffix", "Suffix", "BIDS", FieldType::Text, se.BidsSuffix, "T1w, bold, ..."),
                F("BidsTask", "Task", "BIDS", FieldType::Text, se.BidsTask),
                F("BidsRun", "Run", "BIDS", FieldType::Text, se.BidsRun),
                F("BidsPhaseEncodingDirection", "Phase encoding direction", "BIDS", FieldType::Text, se.BidsPhaseEncodingDirection),
                F("BidsExtension", "Extension", "BIDS", FieldType::Text, se.BidsExtension, "File extension of the primary data file, e.g. .nii.gz"),
            };
            for (squirrelSeries &other : sqrl->GetSeriesList(se.studyRowID))
                if (other.GetObjectID() != e.rowID)
                    e.takenIdentities << QString::number(other.SeriesNumber);
            return true;
        }
        default:
            m = "This kind of object cannot be edited yet.";
            return false;
    }
}

/* ------------------------------------------------------------ */
QString ObjectDataString(const PropList &changes) {
    QStringList pairs;
    for (const auto &kv : changes)
        pairs << QString::fromLatin1(QUrl::toPercentEncoding(kv.first)) + "=" + QString::fromLatin1(QUrl::toPercentEncoding(kv.second));
    return pairs.join("&");
}

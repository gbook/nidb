/* ------------------------------------------------------------------------------
  Squirrel partialdate.h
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

#ifndef PARTIALDATE_H
#define PARTIALDATE_H

#include <QDate>
#include <QDateTime>
#include <QString>

/**
 * @brief A date, or date and time, that may be only partly known.
 *
 * Every date and datetime in a squirrel package (date of birth, study and
 * series datetimes, observation and intervention dates, ...) is held as a
 * QString in this class's canonical form, and parsed, checked and formatted
 * through it. A date can be known to the day, the month, or only the year
 * (for example after anonymization), and the time may be unknown.
 *
 * Canonical (written) form - unknown parts are 00, an unknown time is left off:
 *     ""                      unknown
 *     "1990-00-00"            year only
 *     "1990-05-00"            year and month
 *     "1990-05-17"            full date
 *     "1990-05-17 13:45:00"   full date and time
 *
 * Accepted when reading (FromString / Normalize):
 *     - the canonical form above
 *     - ISO 8601 reduced precision: "1990", "1990-05", "1990-05-17",
 *       "1990-05-17T13:45", "1990-05-17T13:45:00.123", with an optional
 *       time zone (Z or +hh:mm), which is ignored
 *     - compact "19900517" and "19900517 134500"
 *     - "0000-00-00 ..." (written by older anonymization) means unknown
 * A time is only kept with a full date; a partial date drops its time.
 */
class PartialDate
{
public:
    PartialDate() {}

    /* parse any accepted form. Empty input gives an empty (unknown) date, which
       is valid. ok, if given, is false if the text is not a date */
    static PartialDate FromString(const QString &s, bool *ok = nullptr);
    static PartialDate FromDate(const QDate &d);
    static PartialDate FromDateTime(const QDateTime &dt);
    static PartialDate Now();

    /* canonical form of s, or an empty string (and ok = false) if s is not a date */
    static QString Normalize(const QString &s, bool *ok = nullptr);
    static bool IsValidString(const QString &s);

    bool IsEmpty() const { return year == 0; }
    bool IsFullDate() const { return year > 0 && month > 0 && day > 0; }
    bool HasTime() const { return hour >= 0; }
    int Year() const { return year; }
    int Month() const { return month; }
    int Day() const { return day; }

    /* reduced copies, for anonymization */
    PartialDate YearOnly() const;
    PartialDate WithoutTime() const;

    /* conversions. ToDate() and ToDateTime() are invalid unless the date is full;
       ToDateTime() uses midnight when the time is unknown */
    QDate ToDate() const;
    QDateTime ToDateTime() const;
    QString ToString() const;       /* canonical form, written to squirrel.json */
    QString ToIsoString() const;    /* ISO 8601 reduced precision: "1990", "1990-05", "1990-05-17T13:45:00" */

    bool operator==(const PartialDate &o) const;
    bool operator!=(const PartialDate &o) const { return !(*this == o); }
    bool operator<(const PartialDate &o) const;    /* unknown parts sort first */

private:
    int year = 0;       /* 0 = unknown (the whole date is unknown) */
    int month = 0;      /* 0 = unknown */
    int day = 0;        /* 0 = unknown */
    int hour = -1;      /* -1 = no time */
    int minute = 0;
    int second = 0;
};

#endif // PARTIALDATE_H

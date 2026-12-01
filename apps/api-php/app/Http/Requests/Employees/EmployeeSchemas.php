<?php

namespace App\Http\Requests\Employees;

/** Shared class-validator schemas of employees/dto/employee.dto.ts (see NestValidator). */
final class EmployeeSchemas
{
    /** 10-digit Indian mobile number (starts with 6-9). */
    public const MOBILE_PATTERN = '/^[6-9][0-9]{9}$/';

    private const MOBILE_MSG = 'Please enter a valid 10-digit mobile number.';

    private const EMAIL_MSG = 'Please enter a valid email address.';

    private static function optStrings(array $names): array
    {
        $out = [];
        foreach ($names as $n) {
            $out[$n] = ['opt', 'str'];
        }

        return $out;
    }

    public static function personal(): array
    {
        return self::optStrings([
            'nationality', 'religion', 'fatherName', 'motherName', 'spouseName', 'addressLine1', 'addressLine2',
            'city', 'state', 'country', 'pincode', 'permanentLine1', 'permanentLine2', 'permanentCity',
            'permanentState', 'permanentCountry', 'permanentPincode',
        ]);
    }

    public static function employment(): array
    {
        return [
            'employmentType' => ['opt', 'in:Full Time|Part Time'],
            'workLocation' => ['opt', 'str'], 'grade' => ['opt', 'str'], 'band' => ['opt', 'str'],
            'costCenter' => ['opt', 'str'], 'shiftCode' => ['opt', 'str'], 'noticePeriodDays' => ['opt', 'int'],
            'offerDate' => ['opt', 'date'], 'contractEndAt' => ['opt', 'date'], 'notes' => ['opt', 'str'],
        ];
    }

    public static function bank(): array
    {
        return self::optStrings(['accountHolder', 'bankName', 'accountNumber', 'ifsc', 'branch', 'accountType']);
    }

    public static function government(): array
    {
        return self::optStrings(['aadhaarNumber', 'panNumber', 'passportNumber', 'uan', 'pfNumber', 'esicNumber']);
    }

    public static function familyMember(): array
    {
        return [
            'id' => ['opt', 'str'], 'name' => ['str'], 'relation' => ['str'],
            'dateOfBirth' => ['opt', 'date'], 'isDependent' => ['opt', 'bool'],
        ];
    }

    public static function emergencyContact(): array
    {
        return [
            'id' => ['opt', 'str'], 'name' => ['str'], 'relation' => ['opt', 'str'], 'phone' => ['str'],
            'email' => ['opt', 'email'], 'address' => ['opt', 'str'], 'isPrimary' => ['opt', 'bool'],
        ];
    }

    /** Nested blocks shared by create / update. */
    public static function nestedBlocks(): array
    {
        return [
            'personal' => ['opt', ['nested' => self::personal()]],
            'employment' => ['opt', ['nested' => self::employment()]],
            'bank' => ['opt', ['nested' => self::bank()]],
            'government' => ['opt', ['nested' => self::government()]],
            'familyMembers' => ['opt', 'arr', ['nestedEach' => self::familyMember()]],
            'emergencyContacts' => ['opt', 'arr', ['nestedEach' => self::emergencyContact()]],
        ];
    }

    /** class-transformer @Transform of email / mobile. */
    public static function transformContacts(array $data): array
    {
        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = mb_strtolower(trim($data['email']));
        }
        if (isset($data['mobile']) && is_string($data['mobile'])) {
            $data['mobile'] = preg_replace('/[\s-]/', '', $data['mobile']);
        }

        return $data;
    }

    public static function emailRule(): array
    {
        return ['rule' => 'email', 'msg' => self::EMAIL_MSG];
    }

    /** @return array<int,array> IsString + Matches, same message (class-validator reports both). */
    public static function mobileRules(): array
    {
        return [['rule' => 'str', 'msg' => self::MOBILE_MSG], ['match' => self::MOBILE_PATTERN, 'msg' => self::MOBILE_MSG]];
    }

    public static function status(): string
    {
        return 'in:ACTIVE|PROBATION|NOTICE|INACTIVE|TERMINATED|RESIGNED';
    }
}

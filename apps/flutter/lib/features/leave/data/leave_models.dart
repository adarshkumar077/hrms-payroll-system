import '../../../core/util/dates.dart';

class LeaveType {
  const LeaveType({
    required this.id,
    required this.code,
    required this.name,
    this.description,
    this.isPaid = true,
    this.requiresApproval = true,
    this.requiresAttachment = false,
    this.maxDaysPerRequest,
    this.allowHalfDay = true,
    this.isActive = true,
  });

  final String id;
  final String code;
  final String name;
  final String? description;
  final bool isPaid;
  final bool requiresApproval;
  final bool requiresAttachment;
  final num? maxDaysPerRequest;
  final bool allowHalfDay;
  final bool isActive;

  factory LeaveType.fromJson(Map<String, dynamic> j) => LeaveType(
        id: j['id'] as String,
        code: (j['code'] ?? '') as String,
        name: (j['name'] ?? '') as String,
        description: j['description'] as String?,
        isPaid: j['isPaid'] != false,
        requiresApproval: j['requiresApproval'] != false,
        requiresAttachment: j['requiresAttachment'] == true,
        maxDaysPerRequest: j['maxDaysPerRequest'] as num?,
        allowHalfDay: j['allowHalfDay'] != false,
        isActive: j['isActive'] != false,
      );
}

class LeaveBalance {
  const LeaveBalance({
    required this.leaveTypeId,
    required this.available,
    this.opening = 0,
    this.accrued = 0,
    this.used = 0,
    this.type,
  });

  final String leaveTypeId;
  final num available;
  final num opening;
  final num accrued;
  final num used;
  final LeaveType? type;

  factory LeaveBalance.fromJson(Map<String, dynamic> j) => LeaveBalance(
        leaveTypeId: j['leaveTypeId'] as String,
        available: (j['available'] as num?) ?? 0,
        opening: (j['opening'] as num?) ?? 0,
        accrued: (j['accrued'] as num?) ?? 0,
        used: (j['used'] as num?) ?? 0,
        type: j['leaveType'] is Map
            ? LeaveType.fromJson((j['leaveType'] as Map).cast<String, dynamic>())
            : null,
      );
}

class ApprovalStep {
  const ApprovalStep(
      {required this.order, required this.role, required this.status, this.comment});
  final int order;
  final String role;
  final String status;
  final String? comment;

  factory ApprovalStep.fromJson(Map<String, dynamic> j) => ApprovalStep(
        order: (j['stepOrder'] as num?)?.toInt() ?? 0,
        role: (j['approverRole'] ?? '') as String,
        status: (j['status'] ?? '') as String,
        comment: j['comment'] as String?,
      );
}

class LeaveApplication {
  const LeaveApplication({
    required this.id,
    required this.fromDate,
    required this.toDate,
    required this.days,
    required this.status,
    this.isHalfDay = false,
    this.halfDaySession,
    this.reason,
    this.type,
    this.employeeName,
    this.employeeCode,
    this.steps = const [],
  });

  final String id;
  final String fromDate;
  final String toDate;
  final num days;
  final String status;
  final bool isHalfDay;
  final String? halfDaySession;
  final String? reason;
  final LeaveType? type;
  final String? employeeName;
  final String? employeeCode;
  final List<ApprovalStep> steps;

  bool get isPending => status == 'PENDING';

  factory LeaveApplication.fromJson(Map<String, dynamic> j) {
    final emp = j['employee'];
    return LeaveApplication(
      id: j['id'] as String,
      fromDate: dateKeyOf(j['fromDate']),
      toDate: dateKeyOf(j['toDate']),
      days: (j['days'] as num?) ?? 0,
      status: (j['status'] ?? '') as String,
      isHalfDay: j['isHalfDay'] == true,
      halfDaySession: j['halfDaySession'] as String?,
      reason: j['reason'] as String?,
      type: j['leaveType'] is Map
          ? LeaveType.fromJson((j['leaveType'] as Map).cast<String, dynamic>())
          : null,
      employeeName: emp is Map
          ? [emp['firstName'], emp['lastName']]
              .where((e) => e != null && e.toString().isNotEmpty)
              .join(' ')
          : null,
      employeeCode: emp is Map ? emp['employeeCode'] as String? : null,
      steps: [
        for (final s in (j['steps'] as List? ?? const []))
          ApprovalStep.fromJson((s as Map).cast<String, dynamic>())
      ],
    );
  }
}

class LedgerEntry {
  const LedgerEntry({
    required this.entryType,
    required this.days,
    required this.balanceAfter,
    required this.createdAt,
    this.note,
  });
  final String entryType;
  final num days;
  final num balanceAfter;
  final String createdAt;
  final String? note;

  factory LedgerEntry.fromJson(Map<String, dynamic> j) => LedgerEntry(
        entryType: (j['entryType'] ?? '') as String,
        days: (j['days'] as num?) ?? 0,
        balanceAfter: (j['balanceAfter'] as num?) ?? 0,
        createdAt: dateKeyOf(j['createdAt']),
        note: j['note'] as String?,
      );
}

/// One row of the balance sheet (L11).
class SheetRow {
  const SheetRow(
      {required this.employeeId,
      required this.name,
      required this.code,
      required this.balances});
  final String employeeId;
  final String name;
  final String code;
  final List<LeaveBalance> balances;

  factory SheetRow.fromJson(Map<String, dynamic> j) {
    final e = (j['employee'] as Map).cast<String, dynamic>();
    return SheetRow(
      employeeId: e['id'] as String,
      code: (e['employeeCode'] ?? '') as String,
      name: [e['firstName'], e['lastName']]
          .where((x) => x != null && x.toString().isNotEmpty)
          .join(' '),
      balances: [
        for (final b in (j['balances'] as List? ?? const []))
          LeaveBalance.fromJson((b as Map).cast<String, dynamic>())
      ],
    );
  }
}

/// Body of POST /me/leave/apply.
class ApplyRequest {
  const ApplyRequest({
    required this.leaveTypeId,
    required this.fromDate,
    required this.toDate,
    this.isHalfDay = false,
    this.halfDaySession,
    this.reason,
    this.otherTypeNote,
    this.attachmentUrl,
  });

  final String leaveTypeId;
  final String fromDate;
  final String toDate;
  final bool isHalfDay;
  final String? halfDaySession;
  final String? reason;
  final String? otherTypeNote;
  final String? attachmentUrl;

  Map<String, dynamic> toJson() => {
        'leaveTypeId': leaveTypeId,
        'fromDate': fromDate,
        'toDate': toDate,
        if (isHalfDay) 'isHalfDay': true,
        if (isHalfDay) 'halfDaySession': halfDaySession ?? 'FIRST',
        if ((reason ?? '').isNotEmpty) 'reason': reason,
        if ((otherTypeNote ?? '').isNotEmpty) 'otherTypeNote': otherTypeNote,
        if ((attachmentUrl ?? '').isNotEmpty) 'attachmentUrl': attachmentUrl,
      };
}

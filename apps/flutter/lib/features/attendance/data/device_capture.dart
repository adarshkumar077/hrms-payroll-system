import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:geolocator/geolocator.dart';
import 'package:image_picker/image_picker.dart';

/// Raised with a user-presentable message when the camera or GPS is
/// unavailable or denied.
class CaptureException implements Exception {
  CaptureException(this.message);
  final String message;
  @override
  String toString() => message;
}

class GeoFix {
  const GeoFix(this.latitude, this.longitude, this.accuracyM);
  final double latitude;
  final double longitude;
  final double? accuracyM;
}

/// Camera + GPS access, behind an interface so tests can fake it.
/// On mobile this uses the native camera and location services; on web it uses
/// the browser (image_picker opens the camera or a file chooser, geolocator
/// uses navigator.geolocation; both need HTTPS or localhost).
abstract class DeviceCapture {
  /// Returns a `data:image/jpeg;base64,...` URL, or null if cancelled.
  Future<String?> takeSelfie();
  Future<GeoFix> locate();
}

class PlatformDeviceCapture implements DeviceCapture {
  final _picker = ImagePicker();

  @override
  Future<String?> takeSelfie() async {
    try {
      final shot = await _picker.pickImage(
        source: ImageSource.camera,
        preferredCameraDevice: CameraDevice.front,
        maxWidth: 800,
        imageQuality: 70,
      );
      if (shot == null) return null;
      final bytes = await shot.readAsBytes();
      return 'data:image/jpeg;base64,${base64Encode(bytes)}';
    } catch (e) {
      throw CaptureException(kIsWeb
          ? 'Camera is not available. Allow camera access for this site '
              '(HTTPS is required) or choose a photo when asked.'
          : 'Camera is not available. Allow camera access in Settings and try again.');
    }
  }

  @override
  Future<GeoFix> locate() async {
    try {
      if (!kIsWeb && !await Geolocator.isLocationServiceEnabled()) {
        throw CaptureException('Turn on location services and try again.');
      }
      var perm = await Geolocator.checkPermission();
      if (perm == LocationPermission.denied) {
        perm = await Geolocator.requestPermission();
      }
      if (perm == LocationPermission.denied ||
          perm == LocationPermission.deniedForever) {
        throw CaptureException(
            'Location permission denied. Allow location access to mark attendance.');
      }
      final p = await Geolocator.getCurrentPosition(
        locationSettings: const LocationSettings(
          accuracy: LocationAccuracy.high,
          timeLimit: Duration(seconds: 20),
        ),
      );
      return GeoFix(p.latitude, p.longitude, p.accuracy);
    } on CaptureException {
      rethrow;
    } catch (_) {
      throw CaptureException(
          'Could not get your location. Check permissions and try again.');
    }
  }
}

final deviceCaptureProvider =
    Provider<DeviceCapture>((ref) => PlatformDeviceCapture());

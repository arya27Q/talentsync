import 'package:flutter/material.dart';

/// Official TalentSync brand logo widget using the bundled raster assets.
class BrandLogo extends StatelessWidget {
  const BrandLogo.mark({
    super.key,
    this.size = 48,
    this.borderRadius = 14,
    this.showShadow = false,
  }) : _isWordmark = false,
       height = null;

  const BrandLogo.wordmark({
    super.key,
    this.height = 56,
  }) : _isWordmark = true,
       size = null,
       borderRadius = 0,
       showShadow = false;

  static const String squareAssetPath =
      'assets/images/talentsync_logo_square.png';
  static const String transparentAssetPath =
      'assets/images/talentsync_logo_transparent.png';

  final bool _isWordmark;
  final double? size;
  final double? height;
  final double borderRadius;
  final bool showShadow;

  @override
  Widget build(BuildContext context) {
    if (_isWordmark) {
      return Semantics(
        label: 'Logo TalentSync',
        image: true,
        child: Image.asset(
          transparentAssetPath,
          height: height,
          fit: BoxFit.contain,
          filterQuality: FilterQuality.high,
        ),
      );
    }

    final resolvedSize = size ?? 48;
    return Semantics(
      label: 'Logo TalentSync',
      image: true,
      child: Container(
        width: resolvedSize,
        height: resolvedSize,
        decoration: BoxDecoration(
          color: const Color(0xFFA9D9D9),
          borderRadius: BorderRadius.circular(borderRadius),
          border: Border.all(
            color: const Color(0xFF05264A).withValues(alpha: 0.08),
          ),
          boxShadow: showShadow
              ? [
                  BoxShadow(
                    color: const Color(0xFF0F172A).withValues(alpha: 0.10),
                    blurRadius: 14,
                    offset: const Offset(0, 5),
                  ),
                ]
              : null,
        ),
        clipBehavior: Clip.antiAlias,
        child: Image.asset(
          squareAssetPath,
          width: resolvedSize,
          height: resolvedSize,
          fit: BoxFit.cover,
          filterQuality: FilterQuality.high,
        ),
      ),
    );
  }
}
